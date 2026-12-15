<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Services;

use AegisGuard\Bot\Config\Env;
use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\I18n\Translator;
use AegisGuard\Bot\Security\InputValidator;
use AegisGuard\Bot\Security\PermissionService;
use AegisGuard\Bot\Telegram\ApiClient;

/**
 * Complete Moderation & Warning Engine:
 * Ban, TBan, SBan, DBan, Kick, Softban, Mute, TMute, SMute, DMute, Unban, Unmute,
 * Warn, SWarn, DWarn, Unwarn, ResetWarns, Purge, Global Ban, Promote/Demote.
 */
final class ModerationService
{
    public function __construct(
        private readonly ApiClient $api,
        private readonly ChatSettingsService $settings,
        private readonly PermissionService $permissions,
        private readonly Translator $i18n
    ) {
    }

    public function banUser(int $chatId, int $targetId, int $actorId, string $reason = '', int $durationSec = 0, bool $silent = false, ?int $replyToMessageId = null): array
    {
        if ($this->settings->isFeatureEnabled($chatId, 'protect_admins_from_mod') && $this->permissions->isChatAdmin($chatId, $targetId)) {
            return ['ok' => false, 'error' => 'cannot_mod_admin'];
        }

        $until = $durationSec > 0 ? (time() + $durationSec) : 0;
        $res = $this->api->banChatMember($chatId, $targetId, $until);
        if (empty($res['ok'])) {
            return ['ok' => false, 'error' => (string) ($res['description'] ?? 'api_error')];
        }

        $actionType = $durationSec > 0 ? 'tban' : 'ban';
        $expiresAt = $until > 0 ? date('Y-m-d H:i:s', $until) : null;

        Connection::execute(
            'INSERT INTO moderation_actions (chat_id, user_id, actor_id, action_type, reason, expires_at, is_active)
             VALUES (?, ?, ?, ?, ?, ?, 1)',
            [$chatId, $targetId, $actorId, $actionType, $reason !== '' ? $reason : null, $expiresAt]
        );
        Connection::execute(
            'INSERT INTO chat_members (chat_id, user_id, role) VALUES (?, ?, "banned")
             ON DUPLICATE KEY UPDATE role = "banned"',
            [$chatId, $targetId]
        );
        $this->settings->logAudit($chatId, $actorId, $actionType, ['target' => $targetId, 'reason' => $reason, 'duration' => $durationSec]);
        $this->sendLogAlert($chatId, $actionType, $targetId, $actorId, $reason, $durationSec);

        if (!$silent) {
            $lang = $this->settings->getChatLanguage($chatId);
            $msg = $this->i18n->get($lang, $durationSec > 0 ? 'mod_tban_ok' : 'mod_ban_ok', [
                'user' => InputValidator::userMention($targetId, (string) $targetId),
                'duration' => InputValidator::formatDuration($durationSec),
                'reason' => $reason !== '' ? InputValidator::escapeHtml($reason) : '-',
            ]);
            $extra = $replyToMessageId !== null ? ['reply_to_message_id' => $replyToMessageId] : [];
            $this->api->sendMessage($chatId, $msg, null, $extra);
        }

        return ['ok' => true];
    }

    public function unbanUser(int $chatId, int $targetId, int $actorId, bool $silent = false, ?int $replyToMessageId = null): array
    {
        $res = $this->api->unbanChatMember($chatId, $targetId, true);
        if (empty($res['ok'])) {
            return ['ok' => false, 'error' => (string) ($res['description'] ?? 'api_error')];
        }

        Connection::execute(
            "UPDATE moderation_actions SET is_active = 0 WHERE chat_id = ? AND user_id = ? AND action_type IN ('ban', 'tban', 'softban')",
            [$chatId, $targetId]
        );
        Connection::execute(
            'UPDATE chat_members SET role = "member" WHERE chat_id = ? AND user_id = ? AND role = "banned"',
            [$chatId, $targetId]
        );
        $this->settings->logAudit($chatId, $actorId, 'unban', ['target' => $targetId]);

        if (!$silent) {
            $lang = $this->settings->getChatLanguage($chatId);
            $extra = $replyToMessageId !== null ? ['reply_to_message_id' => $replyToMessageId] : [];
            $this->api->sendMessage($chatId, $this->i18n->get($lang, 'mod_unban_ok', [
                'user' => InputValidator::userMention($targetId, (string) $targetId),
            ]), null, $extra);
        }

        return ['ok' => true];
    }

    public function kickUser(int $chatId, int $targetId, int $actorId, string $reason = '', bool $softban = false, ?int $replyToMessageId = null): array
    {
        if ($this->settings->isFeatureEnabled($chatId, 'protect_admins_from_mod') && $this->permissions->isChatAdmin($chatId, $targetId)) {
            return ['ok' => false, 'error' => 'cannot_mod_admin'];
        }

        $res = $this->api->banChatMember($chatId, $targetId, 0, $softban);
        if (empty($res['ok'])) {
            return ['ok' => false, 'error' => (string) ($res['description'] ?? 'api_error')];
        }
        $this->api->unbanChatMember($chatId, $targetId, true);

        $actionType = $softban ? 'softban' : 'kick';
        Connection::execute(
            'INSERT INTO moderation_actions (chat_id, user_id, actor_id, action_type, reason, is_active) VALUES (?, ?, ?, ?, ?, 0)',
            [$chatId, $targetId, $actorId, $actionType, $reason !== '' ? $reason : null]
        );
        $this->settings->logAudit($chatId, $actorId, $actionType, ['target' => $targetId, 'reason' => $reason]);
        $this->sendLogAlert($chatId, $actionType, $targetId, $actorId, $reason);

        $lang = $this->settings->getChatLanguage($chatId);
        $extra = $replyToMessageId !== null ? ['reply_to_message_id' => $replyToMessageId] : [];
        $this->api->sendMessage($chatId, $this->i18n->get($lang, 'mod_kick_ok', [
            'user' => InputValidator::userMention($targetId, (string) $targetId),
            'reason' => $reason !== '' ? InputValidator::escapeHtml($reason) : '-',
        ]), null, $extra);

        return ['ok' => true];
    }

    public function muteUser(int $chatId, int $targetId, int $actorId, string $reason = '', int $durationSec = 0, bool $silent = false, ?int $replyToMessageId = null): array
    {
        if ($this->settings->isFeatureEnabled($chatId, 'protect_admins_from_mod') && $this->permissions->isChatAdmin($chatId, $targetId)) {
            return ['ok' => false, 'error' => 'cannot_mod_admin'];
        }

        $res = $this->api->muteUser($chatId, $targetId, $durationSec);
        if (empty($res['ok'])) {
            return ['ok' => false, 'error' => (string) ($res['description'] ?? 'api_error')];
        }

        $actionType = $durationSec > 0 ? 'tmute' : 'mute';
        $expiresAt = $durationSec > 0 ? date('Y-m-d H:i:s', time() + $durationSec) : null;

        Connection::execute(
            'INSERT INTO moderation_actions (chat_id, user_id, actor_id, action_type, reason, expires_at, is_active)
             VALUES (?, ?, ?, ?, ?, ?, 1)',
            [$chatId, $targetId, $actorId, $actionType, $reason !== '' ? $reason : null, $expiresAt]
        );
        Connection::execute(
            'INSERT INTO chat_members (chat_id, user_id, role) VALUES (?, ?, "muted")
             ON DUPLICATE KEY UPDATE role = "muted"',
            [$chatId, $targetId]
        );
        $this->settings->logAudit($chatId, $actorId, $actionType, ['target' => $targetId, 'reason' => $reason, 'duration' => $durationSec]);
        $this->sendLogAlert($chatId, $actionType, $targetId, $actorId, $reason, $durationSec);

        if (!$silent) {
            $lang = $this->settings->getChatLanguage($chatId);
            $keyboard = [[
                ['text' => '🔊 ' . $this->i18n->get($lang, 'btn_unmute'), 'callback_data' => "mod:unmute:{$chatId}:{$targetId}"],
            ]];
            $msg = $this->i18n->get($lang, $durationSec > 0 ? 'mod_tmute_ok' : 'mod_mute_ok', [
                'user' => InputValidator::userMention($targetId, (string) $targetId),
                'duration' => InputValidator::formatDuration($durationSec),
                'reason' => $reason !== '' ? InputValidator::escapeHtml($reason) : '-',
            ]);
            $extra = $replyToMessageId !== null ? ['reply_to_message_id' => $replyToMessageId] : [];
            $this->api->sendMessage($chatId, $msg, $keyboard, $extra);
        }

        return ['ok' => true];
    }

    public function unmuteUser(int $chatId, int $targetId, int $actorId, bool $silent = false, ?int $replyToMessageId = null): array
    {
        $res = $this->api->unmuteUser($chatId, $targetId);
        if (empty($res['ok'])) {
            return ['ok' => false, 'error' => (string) ($res['description'] ?? 'api_error')];
        }

        Connection::execute(
            "UPDATE moderation_actions SET is_active = 0 WHERE chat_id = ? AND user_id = ? AND action_type IN ('mute', 'tmute')",
            [$chatId, $targetId]
        );
        Connection::execute(
            'UPDATE chat_members SET role = "member" WHERE chat_id = ? AND user_id = ? AND role = "muted"',
            [$chatId, $targetId]
        );
        $this->settings->logAudit($chatId, $actorId, 'unmute', ['target' => $targetId]);

        if (!$silent) {
            $lang = $this->settings->getChatLanguage($chatId);
            $extra = $replyToMessageId !== null ? ['reply_to_message_id' => $replyToMessageId] : [];
            $this->api->sendMessage($chatId, $this->i18n->get($lang, 'mod_unmute_ok', [
                'user' => InputValidator::userMention($targetId, (string) $targetId),
            ]), null, $extra);
        }

        return ['ok' => true];
    }

    public function warnUser(int $chatId, int $targetId, int $actorId, string $reason = '', bool $silent = false, ?int $replyToMessageId = null): array
    {
        if ($this->settings->isFeatureEnabled($chatId, 'protect_admins_from_mod') && $this->permissions->isChatAdmin($chatId, $targetId)) {
            return ['ok' => false, 'error' => 'cannot_mod_admin'];
        }

        $cfg = $this->settings->getSettings($chatId);
        $warnLimit = max(1, (int) ($cfg['warn_limit'] ?? 3));
        $warnMode = (string) ($cfg['warn_mode'] ?? 'mute');
        $warnDuration = (int) ($cfg['warn_duration_sec'] ?? 3600);

        Connection::execute(
            'INSERT INTO warnings (chat_id, user_id, issued_by, reason, is_active) VALUES (?, ?, ?, ?, 1)',
            [$chatId, $targetId, $actorId, $reason !== '' ? $reason : null]
        );

        $countRow = Connection::fetchOne(
            'SELECT COUNT(*) AS cnt FROM warnings WHERE chat_id = ? AND user_id = ? AND is_active = 1',
            [$chatId, $targetId]
        );
        $count = (int) ($countRow['cnt'] ?? 1);
        $this->settings->logAudit($chatId, $actorId, 'warn', ['target' => $targetId, 'count' => $count, 'reason' => $reason]);
        $this->sendLogAlert($chatId, 'warn', $targetId, $actorId, $reason);

        $lang = $this->settings->getChatLanguage($chatId);

        if ($count >= $warnLimit) {
            if ($this->settings->isFeatureEnabled($chatId, 'warn_reset_after_punish')) {
                $this->resetWarns($chatId, $targetId, $actorId);
            }

            match ($warnMode) {
                'ban' => $this->banUser($chatId, $targetId, $actorId, "Warn limit ({$count}/{$warnLimit}) reached", 0, $silent, $replyToMessageId),
                'tban' => $this->banUser($chatId, $targetId, $actorId, "Warn limit ({$count}/{$warnLimit}) reached", $warnDuration, $silent, $replyToMessageId),
                'kick' => $this->kickUser($chatId, $targetId, $actorId, "Warn limit ({$count}/{$warnLimit}) reached", false, $replyToMessageId),
                'softban' => $this->kickUser($chatId, $targetId, $actorId, "Warn limit ({$count}/{$warnLimit}) reached", true, $replyToMessageId),
                'tmute' => $this->muteUser($chatId, $targetId, $actorId, "Warn limit ({$count}/{$warnLimit}) reached", $warnDuration, $silent, $replyToMessageId),
                default => $this->muteUser($chatId, $targetId, $actorId, "Warn limit ({$count}/{$warnLimit}) reached", 0, $silent, $replyToMessageId),
            };

            return ['ok' => true, 'count' => $count, 'limit' => $warnLimit, 'punished' => $warnMode];
        }

        if (!$silent) {
            $keyboard = [[
                ['text' => '↩️ ' . $this->i18n->get($lang, 'btn_remove_warn'), 'callback_data' => "mod:unwarn:{$chatId}:{$targetId}"],
                ['text' => '🔨 ' . $this->i18n->get($lang, 'btn_ban'), 'callback_data' => "mod:ban:{$chatId}:{$targetId}"],
            ]];
            $msg = $this->i18n->get($lang, 'mod_warn_ok', [
                'user' => InputValidator::userMention($targetId, (string) $targetId),
                'count' => $count,
                'limit' => $warnLimit,
                'reason' => $reason !== '' ? InputValidator::escapeHtml($reason) : '-',
            ]);
            $extra = $replyToMessageId !== null ? ['reply_to_message_id' => $replyToMessageId] : [];
            $this->api->sendMessage($chatId, $msg, $keyboard, $extra);
        }

        return ['ok' => true, 'count' => $count, 'limit' => $warnLimit, 'punished' => null];
    }

    public function removeLastWarn(int $chatId, int $targetId, int $actorId): int
    {
        $row = Connection::fetchOne(
            'SELECT id FROM warnings WHERE chat_id = ? AND user_id = ? AND is_active = 1 ORDER BY id DESC LIMIT 1',
            [$chatId, $targetId]
        );
        if ($row !== null) {
            Connection::execute('UPDATE warnings SET is_active = 0 WHERE id = ?', [(int) $row['id']]);
            $this->settings->logAudit($chatId, $actorId, 'unwarn', ['target' => $targetId]);
        }
        $countRow = Connection::fetchOne(
            'SELECT COUNT(*) AS cnt FROM warnings WHERE chat_id = ? AND user_id = ? AND is_active = 1',
            [$chatId, $targetId]
        );
        return (int) ($countRow['cnt'] ?? 0);
    }

    public function resetWarns(int $chatId, int $targetId, int $actorId): void
    {
        Connection::execute(
            'UPDATE warnings SET is_active = 0 WHERE chat_id = ? AND user_id = ? AND is_active = 1',
            [$chatId, $targetId]
        );
        $this->settings->logAudit($chatId, $actorId, 'resetwarns', ['target' => $targetId]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getWarnings(int $chatId, int $targetId): array
    {
        return Connection::fetchAll(
            'SELECT id, issued_by, reason, created_at FROM warnings WHERE chat_id = ? AND user_id = ? AND is_active = 1 ORDER BY id DESC',
            [$chatId, $targetId]
        );
    }

    public function globalBan(int $targetId, int $actorId, string $reason = ''): void
    {
        Connection::execute(
            'INSERT INTO global_bans (user_id, banned_by, reason) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE banned_by = VALUES(banned_by), reason = VALUES(reason)',
            [$targetId, $actorId, $reason !== '' ? $reason : null]
        );
    }

    public function globalUnban(int $targetId): void
    {
        Connection::execute('DELETE FROM global_bans WHERE user_id = ?', [$targetId]);
    }

    public function isGloballyBanned(int $targetId): bool
    {
        $row = Connection::fetchOne('SELECT user_id FROM global_bans WHERE user_id = ?', [$targetId]);
        return $row !== null;
    }

    public function purgeRange(int $chatId, int $fromMessageId, int $toMessageId): int
    {
        $start = min($fromMessageId, $toMessageId);
        $end = max($fromMessageId, $toMessageId);
        $ids = [];
        for ($id = $start; $id <= $end && count($ids) < 200; $id++) {
            $ids[] = $id;
        }
        $this->api->deleteMessages($chatId, $ids);
        return count($ids);
    }

    private function sendLogAlert(int $chatId, string $action, int $targetId, int $actorId, string $reason = '', int $durationSec = 0): void
    {
        if (!$this->settings->isFeatureEnabled($chatId, 'mod_action_log_channel')) {
            return;
        }
        $chat = Connection::fetchOne('SELECT title, log_channel_id FROM chats WHERE chat_id = ?', [$chatId]);
        $logId = (int) ($chat['log_channel_id'] ?? 0);
        if ($logId === 0) {
            $logId = Env::getInt('LOG_CHANNEL_ID', 0);
        }
        if ($logId === 0 || $logId === $chatId) {
            return;
        }

        $lang = $this->settings->getChatLanguage($chatId);
        $title = InputValidator::escapeHtml((string) ($chat['title'] ?? (string) $chatId));
        $dur = $durationSec > 0 ? ' (' . InputValidator::formatDuration($durationSec) . ')' : '';
        $text = $this->i18n->get($lang, 'log_mod_entry', [
            'action' => strtoupper($action) . $dur,
            'chat' => $title,
            'chat_id' => $chatId,
            'target' => $targetId,
            'actor' => $actorId,
            'reason' => $reason !== '' ? InputValidator::escapeHtml($reason) : '-',
        ]);

        $this->api->sendMessage($logId, $text);
    }
}
