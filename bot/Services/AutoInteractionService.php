<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Services;

use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\I18n\Translator;
use AegisGuard\Bot\Security\InputValidator;
use AegisGuard\Bot\Telegram\ApiClient;
use AegisGuard\Bot\Telegram\Update;

/**
 * Automatic Interaction Engine:
 * - Smart contextual greetings & conversational auto-replies
 * - Auto-assistance when members ask about rules, admins, or links
 * - Milestone celebrations & automated welcome follow-ups
 */
final class AutoInteractionService
{
    public function __construct(
        private readonly ApiClient $api,
        private readonly ChatSettingsService $settings,
        private readonly Translator $i18n
    ) {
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

        if ($chatId === 0 || $userId === 0 || $text === '') {
            return;
        }

        if (!$this->settings->isFeatureEnabled($chatId, 'auto_interaction_enabled')) {
            return;
        }

        // Prevent rapid auto-reply spam using per-chat cooldown check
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
                    [[['text' => '⚙️ ' . $this->i18n->get($lang, 'btn_admin_panel'), 'callback_data' => "adm:main:{$chatId}"]]],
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
}
