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
 * Automation, Filters, Notes, Blocklists, Reputation/XP, AFK, Tickets & Scheduled Broadcasts.
 */
final class AutomationService
{
    public function __construct(
        private readonly ApiClient $api,
        private readonly ChatSettingsService $settings,
        private readonly PermissionService $permissions,
        private readonly Translator $i18n
    ) {
    }

    public function handleMessageAutomation(Update $update): void
    {
        $msg = $update->message;
        if ($msg === null || !$update->isGroup()) {
            return;
        }

        $chatId = $update->getChatId();
        $userId = $update->getUserId();
        $text = trim($update->getText());
        $messageId = (int) ($msg['message_id'] ?? 0);

        if ($chatId === 0 || $userId === 0) {
            return;
        }

        // 1. Track XP & message count
        if ($this->settings->isFeatureEnabled($chatId, 'xp_leveling_system')) {
            $this->incrementXp($chatId, $userId);
        }

        // 2. Clear user AFK on activity & notify if replying/mentioning AFK user
        $this->processAfk($chatId, $userId, $msg, $text);

        if ($text === '') {
            return;
        }

        // 3. Reputation ++ / -- on reply
        if (isset($msg['reply_to_message']['from']['id']) && $this->settings->isFeatureEnabled($chatId, 'reputation_karma_system')) {
            $targetId = (int) $msg['reply_to_message']['from']['id'];
            if ($targetId > 0 && $targetId !== $userId && empty($msg['reply_to_message']['from']['is_bot'])) {
                if (in_array($text, ['+', '++', '+1', '👍', 'شكرا', 'thanks', 'thx'], true) && $this->settings->isFeatureEnabled($chatId, 'reputation_plus_trigger')) {
                    $this->changeReputation($chatId, $targetId, 1, $messageId);
                } elseif (in_array($text, ['-', '--', '-1', '👎'], true) && $this->settings->isFeatureEnabled($chatId, 'reputation_minus_trigger')) {
                    $this->changeReputation($chatId, $targetId, -1, $messageId);
                }
            }
        }

        // 4. Hashtag #note retrieval
        if ($this->settings->isFeatureEnabled($chatId, 'notes_hashtag_get') && preg_match('/^#([a-zA-Z0-9_\p{Arabic}]{1,64})$/u', $text, $m)) {
            $note = $this->getNote($chatId, $m[1]);
            if ($note !== null) {
                $this->sendNote($chatId, $note, $messageId);
                return;
            }
        }

        // 5. Custom filters & #extra triggers
        if ($this->settings->isFeatureEnabled($chatId, 'custom_filters_enabled')) {
            $this->matchFilters($chatId, $userId, $text, $messageId);
        }
    }

    public function saveFilter(int $chatId, string $keyword, string $rawReply, int $actorId, string $matchType = 'contains'): void
    {
        $parsed = InputValidator::parseButtonMarkup($rawReply);
        $btnJson = $parsed['keyboard'] !== [] ? json_encode($parsed['keyboard'], JSON_UNESCAPED_UNICODE) : null;

        Connection::execute(
            'INSERT INTO filters (chat_id, trigger_keyword, match_type, reply_text, buttons_json, created_by)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE match_type = VALUES(match_type), reply_text = VALUES(reply_text), buttons_json = VALUES(buttons_json)',
            [$chatId, mb_strtolower($keyword, 'UTF-8'), $matchType, $parsed['clean_text'], $btnJson, $actorId]
        );
    }

    public function deleteFilter(int $chatId, string $keyword): int
    {
        return Connection::execute(
            'DELETE FROM filters WHERE chat_id = ? AND trigger_keyword = ?',
            [$chatId, mb_strtolower($keyword, 'UTF-8')]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listFilters(int $chatId): array
    {
        return Connection::fetchAll('SELECT trigger_keyword, match_type FROM filters WHERE chat_id = ? ORDER BY trigger_keyword ASC', [$chatId]);
    }

    public function saveNote(int $chatId, string $name, string $rawContent, int $actorId, bool $privateOnly = false): void
    {
        $parsed = InputValidator::parseButtonMarkup($rawContent);
        $btnJson = $parsed['keyboard'] !== [] ? json_encode($parsed['keyboard'], JSON_UNESCAPED_UNICODE) : null;

        Connection::execute(
            'INSERT INTO notes (chat_id, note_name, content, buttons_json, private_only, created_by)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE content = VALUES(content), buttons_json = VALUES(buttons_json), private_only = VALUES(private_only)',
            [$chatId, mb_strtolower($name, 'UTF-8'), $parsed['clean_text'], $btnJson, $privateOnly ? 1 : 0, $actorId]
        );
    }

    public function deleteNote(int $chatId, string $name): int
    {
        return Connection::execute(
            'DELETE FROM notes WHERE chat_id = ? AND note_name = ?',
            [$chatId, mb_strtolower($name, 'UTF-8')]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getNote(int $chatId, string $name): ?array
    {
        return Connection::fetchOne(
            'SELECT * FROM notes WHERE chat_id = ? AND note_name = ?',
            [$chatId, mb_strtolower($name, 'UTF-8')]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listNotes(int $chatId): array
    {
        return Connection::fetchAll('SELECT note_name FROM notes WHERE chat_id = ? ORDER BY note_name ASC', [$chatId]);
    }

    /**
     * @param array<string, mixed> $note
     */
    public function sendNote(int $chatId, array $note, ?int $replyToId = null): void
    {
        $keyboard = null;
        if (!empty($note['buttons_json'])) {
            $decoded = json_decode((string) $note['buttons_json'], true);
            if (is_array($decoded)) {
                $keyboard = $decoded;
            }
        }
        $extra = $replyToId !== null ? ['reply_to_message_id' => $replyToId] : [];
        $this->api->sendMessage($chatId, (string) $note['content'], $keyboard, $extra);
    }

    public function addBlacklist(int $chatId, string $pattern, int $actorId, string $actionMode = 'delete', bool $isRegex = false): bool
    {
        if ($isRegex && !InputValidator::isSafeRegex($pattern)) {
            return false;
        }
        Connection::execute(
            'INSERT INTO blacklists (chat_id, pattern, is_regex, action_mode, created_by)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE is_regex = VALUES(is_regex), action_mode = VALUES(action_mode)',
            [$chatId, $pattern, $isRegex ? 1 : 0, $actionMode, $actorId]
        );
        return true;
    }

    public function removeBlacklist(int $chatId, string $pattern): int
    {
        return Connection::execute('DELETE FROM blacklists WHERE chat_id = ? AND pattern = ?', [$chatId, $pattern]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listBlacklists(int $chatId): array
    {
        return Connection::fetchAll('SELECT pattern, is_regex, action_mode FROM blacklists WHERE chat_id = ? ORDER BY id DESC', [$chatId]);
    }

    public function setAfk(int $userId, string $reason): void
    {
        Connection::execute(
            'UPDATE users SET afk_reason = ?, afk_since = NOW() WHERE user_id = ?',
            [$reason !== '' ? $reason : 'AFK', $userId]
        );
    }

    public function createTicket(int $chatId, int $reporterId, ?int $targetUserId, ?int $targetMsgId, string $reason): int
    {
        Connection::execute(
            'INSERT INTO tickets (chat_id, reporter_id, target_user_id, target_message_id, reason, status)
             VALUES (?, ?, ?, ?, ?, "open")',
            [$chatId, $reporterId, $targetUserId, $targetMsgId, $reason !== '' ? $reason : null]
        );
        $row = Connection::fetchOne('SELECT LAST_INSERT_ID() AS id');
        return (int) ($row['id'] ?? 0);
    }

    public function runDueScheduledBroadcasts(): int
    {
        $now = time();
        $rows = Connection::fetchAll(
            'SELECT * FROM scheduled_messages WHERE is_active = 1 AND (? - last_sent_at) >= (interval_minutes * 60) LIMIT 20',
            [$now]
        );
        $sent = 0;
        foreach ($rows as $row) {
            $chatId = (int) $row['chat_id'];
            if ($this->settings->isFeatureEnabled($chatId, 'scheduled_broadcasts')) {
                $this->api->sendMessage($chatId, (string) $row['message_text']);
                $sent++;
            }
            Connection::execute('UPDATE scheduled_messages SET last_sent_at = ? WHERE id = ?', [$now, (int) $row['id']]);
        }
        return $sent;
    }

    private function incrementXp(int $chatId, int $userId): void
    {
        Connection::execute(
            'INSERT INTO chat_members (chat_id, user_id, xp, level, messages_count, last_message_at)
             VALUES (?, ?, 10, 1, 1, NOW())
             ON DUPLICATE KEY UPDATE
               xp = xp + 10,
               level = FLOOR(1 + SQRT((xp + 10) / 50)),
               messages_count = messages_count + 1,
               last_message_at = NOW()',
            [$chatId, $userId]
        );
    }

    private function changeReputation(int $chatId, int $targetId, int $delta, int $replyToId): void
    {
        Connection::execute(
            'INSERT INTO chat_members (chat_id, user_id, reputation) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE reputation = reputation + ?',
            [$chatId, $targetId, $delta, $delta]
        );
        $row = Connection::fetchOne('SELECT reputation FROM chat_members WHERE chat_id = ? AND user_id = ?', [$chatId, $targetId]);
        $rep = (int) ($row['reputation'] ?? 0);
        $lang = $this->settings->getChatLanguage($chatId);
        $this->api->sendMessage(
            $chatId,
            $this->i18n->get($lang, $delta > 0 ? 'rep_increased' : 'rep_decreased', [
                'user' => InputValidator::userMention($targetId, (string) $targetId),
                'rep' => $rep,
            ]),
            null,
            ['reply_to_message_id' => $replyToId]
        );
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function processAfk(int $chatId, int $userId, array $msg, string $text): void
    {
        if (!$this->settings->isFeatureEnabled($chatId, 'afk_status_system')) {
            return;
        }

        $self = Connection::fetchOne('SELECT afk_reason FROM users WHERE user_id = ?', [$userId]);
        if ($self !== null && $self['afk_reason'] !== null && !str_starts_with(strtolower($text), '/afk')) {
            Connection::execute('UPDATE users SET afk_reason = NULL, afk_since = NULL WHERE user_id = ?', [$userId]);
            $lang = $this->settings->getChatLanguage($chatId);
            $this->api->sendMessage($chatId, $this->i18n->get($lang, 'afk_returned', [
                'user' => InputValidator::userMention($userId, (string) $userId),
            ]));
        }

        if (!$this->settings->isFeatureEnabled($chatId, 'afk_mention_auto_reply')) {
            return;
        }

        $replyUserId = (int) ($msg['reply_to_message']['from']['id'] ?? 0);
        if ($replyUserId > 0 && $replyUserId !== $userId) {
            $target = Connection::fetchOne('SELECT afk_reason, first_name FROM users WHERE user_id = ? AND afk_reason IS NOT NULL', [$replyUserId]);
            if ($target !== null) {
                $lang = $this->settings->getChatLanguage($chatId);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'afk_user_is_away', [
                    'user' => InputValidator::escapeHtml((string) ($target['first_name'] ?? 'User')),
                    'reason' => InputValidator::escapeHtml((string) $target['afk_reason']),
                ]));
            }
        }
    }

    private function matchFilters(int $chatId, int $userId, string $text, int $messageId): void
    {
        $filters = Connection::fetchAll('SELECT * FROM filters WHERE chat_id = ?', [$chatId]);
        $lower = mb_strtolower($text, 'UTF-8');

        foreach ($filters as $filter) {
            if (!empty($filter['is_admin_only']) && !$this->permissions->isChatAdmin($chatId, $userId)) {
                continue;
            }
            $kw = (string) $filter['trigger_keyword'];
            $type = (string) ($filter['match_type'] ?? 'contains');

            $matched = match ($type) {
                'exact' => $lower === $kw,
                'prefix' => str_starts_with($lower, $kw),
                'regex' => $this->settings->isFeatureEnabled($chatId, 'filter_regex_support') && InputValidator::matchSafeRegex($kw, $text),
                default => preg_match('/(?:^|\P{L})' . preg_quote($kw, '/') . '(?:\P{L}|$)/u', $lower) === 1,
            };

            if ($matched) {
                $keyboard = null;
                if (!empty($filter['buttons_json'])) {
                    $decoded = json_decode((string) $filter['buttons_json'], true);
                    if (is_array($decoded)) {
                        $keyboard = $decoded;
                    }
                }
                $this->api->sendMessage($chatId, (string) $filter['reply_text'], $keyboard, ['reply_to_message_id' => $messageId]);
                return;
            }
        }
    }
}
