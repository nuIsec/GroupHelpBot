<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Services;

use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\I18n\Translator;
use AegisGuard\Bot\Security\InputValidator;
use AegisGuard\Bot\Security\PermissionService;
use AegisGuard\Bot\Telegram\ApiClient;
use AegisGuard\Bot\Telegram\Update;

/**
 * Channel & Group Automatic Interaction Engine:
 * - Admin-configured custom auto-interaction rules targeting users, admins, or all messages
 * - Channel post automatic interactions (auto_interactions for admins/all)
 * - Group smart greetings, rules quick-assist, and thank-you responses
 */
final class AutoInteractionService
{
    public function __construct(
        private readonly ApiClient $api,
        private readonly ChatSettingsService $settings,
        private readonly PermissionService $permissions,
        private readonly Translator $i18n
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRules(int $chatId): array
    {
        return Connection::fetchAll(
            'SELECT id, target_sender, trigger_pattern, reply_text, is_active FROM auto_interactions WHERE chat_id = ? ORDER BY id DESC LIMIT 30',
            [$chatId]
        );
    }

    public function addRule(int $chatId, string $targetSender, string $triggerPattern, string $replyText, int $createdBy): int
    {
        $target = in_array($targetSender, ['all', 'users', 'admins'], true) ? $targetSender : 'all';
        $pattern = mb_substr(trim($triggerPattern), 0, 255, 'UTF-8');
        if ($pattern === '') {
            $pattern = '*';
        }
        $reply = trim($replyText);

        Connection::execute(
            'INSERT INTO auto_interactions (chat_id, target_sender, trigger_pattern, reply_text, is_active, created_by)
             VALUES (?, ?, ?, ?, 1, ?)',
            [$chatId, $target, $pattern, $reply, $createdBy]
        );
        $this->settings->setFeature($chatId, 'auto_interaction_enabled', true, $createdBy);

        return (int) Connection::lastInsertId();
    }

    public function toggleRule(int $chatId, int $ruleId): bool
    {
        $row = Connection::fetchOne(
            'SELECT is_active FROM auto_interactions WHERE id = ? AND chat_id = ?',
            [$ruleId, $chatId]
        );
        if ($row === null) {
            return false;
        }
        $next = empty($row['is_active']) ? 1 : 0;
        Connection::execute(
            'UPDATE auto_interactions SET is_active = ? WHERE id = ? AND chat_id = ?',
            [$next, $ruleId, $chatId]
        );
        return $next === 1;
    }

    public function deleteRule(int $chatId, int $ruleId): bool
    {
        $affected = Connection::execute(
            'DELETE FROM auto_interactions WHERE id = ? AND chat_id = ?',
            [$ruleId, $chatId]
        );
        return $affected > 0;
    }

    /**
     * Parses "trigger | reply" payload into normalized components.
     *
     * @return array{trigger: string, reply: string}|null
     */
    public function parseRulePayload(string $raw): ?array
    {
        if (!str_contains($raw, '|')) {
            return null;
        }
        [$trigger, $reply] = explode('|', $raw, 2);
        $trigger = trim($trigger);
        $reply = trim($reply);
        if ($trigger === '' || $reply === '') {
            return null;
        }
        return ['trigger' => $trigger, 'reply' => $reply];
    }

    public function processChannelPost(int $channelId, int $messageId, string $text): void
    {
        if ($channelId === 0 || $messageId === 0 || trim($text) === '') {
            return;
        }

        $rules = Connection::fetchAll(
            "SELECT trigger_pattern, reply_text FROM auto_interactions
             WHERE chat_id = ? AND is_active = 1 AND target_sender IN ('admins', 'all')
             ORDER BY id ASC",
            [$channelId]
        );
        if ($rules === []) {
            return;
        }

        if (!$this->settings->isFeatureEnabled($channelId, 'auto_interaction_enabled')) {
            return;
        }

        $this->executeMatchingRule($channelId, $messageId, $text, $rules);
    }

    public function process(Update $update): void
    {
        $msg = $update->message;
        if ($msg === null || !$update->isGroup()) {
            return;
        }

        $chatId = $update->getChatId();
        $userId = $update->getUserId();
        $messageId = (int) ($msg['message_id'] ?? 0);
        $text = trim($update->getText());

        if ($chatId === 0 || $text === '') {
            return;
        }

        $isAdminSender = isset($msg['sender_chat']) || ($userId > 0 && $this->permissions->isChatAdmin($chatId, $userId));

        if ($this->settings->isFeatureEnabled($chatId, 'auto_interaction_enabled')) {
            $allowedTargets = $isAdminSender ? "('admins', 'all')" : "('users', 'all')";
            $rules = Connection::fetchAll(
                "SELECT trigger_pattern, reply_text FROM auto_interactions
                 WHERE chat_id = ? AND is_active = 1 AND target_sender IN {$allowedTargets}
                 ORDER BY id ASC",
                [$chatId]
            );
            if ($rules !== [] && $this->executeMatchingRule($chatId, $messageId, $text, $rules)) {
                return;
            }
        } else {
            return;
        }

        if ($userId === 0) {
            return;
        }

        $lower = mb_strtolower($text, 'UTF-8');
        $lang = $this->settings->getChatLanguage($chatId);
        $name = (string) ($msg['from']['first_name'] ?? 'Member');
        $mention = InputValidator::userMention($userId, $name);

        // 1. Greeting auto-interaction
        if ($this->settings->isFeatureEnabled($chatId, 'auto_interact_greetings')) {
            $greetings = ['hello', 'hi', 'hey', 'good morning', 'good evening', 'السلام عليكم', 'مرحبا', 'اهلا', 'هلا', 'صباح الخير', 'مساء الخير', 'привет', 'hola', '안녕', '你好', 'halo', 'merhaba'];
            if (in_array($lower, $greetings, true)) {
                $this->api->sendMessage(
                    $chatId,
                    $this->i18n->get($lang, 'auto_greet_reply', ['user' => $mention]),
                    null,
                    ['reply_to_message_id' => $messageId]
                );
                return;
            }
        }

        // 2. Rules quick-assist auto-interaction
        if ($this->settings->isFeatureEnabled($chatId, 'auto_interact_rules_assist')) {
            if (preg_match('/^(?:rules|group rules|القوانين|قوانين|правила|reglas|규칙|aturan|kurallar)\??$/iu', $text)) {
                $row = Connection::fetchOne('SELECT rules_text FROM chats WHERE chat_id = ?', [$chatId]);
                $rules = !empty($row['rules_text']) ? InputValidator::escapeHtml((string) $row['rules_text']) : $this->i18n->get($lang, 'rules_empty');
                $this->api->sendMessage(
                    $chatId,
                    "📜 <b>" . $this->i18n->get($lang, 'rules_title') . "</b>\n\n{$rules}",
                    null,
                    ['reply_to_message_id' => $messageId]
                );
                return;
            }
        }

        // 3. Thank-you / appreciation auto-interaction
        if ($this->settings->isFeatureEnabled($chatId, 'auto_interact_thanks')) {
            if (preg_match('/^(?:thank you|thanks|ty|شكرا|شكراً|спасибо|gracias|감사합니다|terima kasih|teşekkürler)[!.\s]*$/iu', $text)) {
                $this->api->sendMessage(
                    $chatId,
                    $this->i18n->get($lang, 'auto_thanks_reply', ['user' => $mention]),
                    null,
                    ['reply_to_message_id' => $messageId]
                );
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $rules
     */
    private function executeMatchingRule(int $chatId, int $messageId, string $text, array $rules): bool
    {
        foreach ($rules as $rule) {
            $pattern = trim((string) ($rule['trigger_pattern'] ?? '*'));
            $matched = $pattern === '*' || mb_stripos($text, $pattern, 0, 'UTF-8') !== false;
            if (!$matched) {
                continue;
            }

            $parsed = InputValidator::parseButtonMarkup((string) $rule['reply_text']);
            $replyHtml = InputValidator::escapeHtml($parsed['clean_text'] !== '' ? $parsed['clean_text'] : (string) $rule['reply_text']);
            $keyboard = $parsed['keyboard'] !== [] ? $parsed['keyboard'] : null;

            $this->api->sendMessage(
                $chatId,
                $replyHtml,
                $keyboard,
                ['reply_to_message_id' => $messageId]
            );
            return true;
        }
        return false;
    }
}
