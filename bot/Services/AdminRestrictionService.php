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
 * Handles:
 * 1. Mandatory Admin Registration & Administrator Assignment
 * 2. Timed Administrator Message Restrictions (for X hours or X days) & Unrestriction
 * 3. Direct User Block / Unblock controls
 */
final class AdminRestrictionService
{
    public function __construct(
        private readonly ApiClient $api,
        private readonly ChatSettingsService $settings,
        private readonly PermissionService $permissions,
        private readonly Translator $i18n
    ) {
    }

    public function requiresRegistration(int $chatId): bool
    {
        if (!Env::getBool('REQUIRE_ADMIN_REGISTRATION', true)) {
            return false;
        }
        return $this->settings->isFeatureEnabled($chatId, 'mandatory_admin_registration');
    }

    public function isAdminRegistered(int $chatId, int $userId): bool
    {
        if ($this->permissions->isSudo($userId)) {
            return true;
        }
        $row = Connection::fetchOne(
            'SELECT is_active FROM admin_registrations WHERE chat_id = ? AND user_id = ?',
            [$chatId, $userId]
        );
        return !empty($row['is_active']);
    }

    public function registerAdmin(int $chatId, int $userId, int $assignedBy, string $roleLabel = 'admin', string $notes = ''): void
    {
        Connection::execute(
            'INSERT INTO admin_registrations (chat_id, user_id, assigned_by, role_label, notes, is_active)
             VALUES (?, ?, ?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE
               assigned_by = VALUES(assigned_by),
               role_label = VALUES(role_label),
               notes = VALUES(notes),
               is_active = 1',
            [$chatId, $userId, $assignedBy, $roleLabel, $notes !== '' ? $notes : null]
        );

        Connection::execute(
            'INSERT INTO chat_members (chat_id, user_id, role) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE role = VALUES(role)',
            [$chatId, $userId, $roleLabel === 'moderator' ? 'moderator' : 'admin']
        );

        $this->settings->logAudit($chatId, $assignedBy, 'admin_registered', [
            'user_id' => $userId,
            'role' => $roleLabel,
        ]);
    }

    public function revokeAssignedAdmin(int $chatId, int $userId, int $actorId): void
    {
        Connection::execute(
            'UPDATE admin_registrations SET is_active = 0 WHERE chat_id = ? AND user_id = ?',
            [$chatId, $userId]
        );
        Connection::execute(
            "UPDATE chat_members SET role = 'member' WHERE chat_id = ? AND user_id = ? AND role IN ('admin', 'moderator')",
            [$chatId, $userId]
        );
        $this->settings->logAudit($chatId, $actorId, 'admin_revoked', ['user_id' => $userId]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRegisteredAdmins(int $chatId): array
    {
        return Connection::fetchAll(
            'SELECT r.user_id, r.role_label, r.assigned_by, r.registered_at, u.first_name, u.username
             FROM admin_registrations r
             LEFT JOIN users u ON u.user_id = r.user_id
             WHERE r.chat_id = ? AND r.is_active = 1
             ORDER BY r.registered_at DESC',
            [$chatId]
        );
    }

    /**
     * Prevents an administrator from sending messages in the chat for X hours or X days.
     * Enforced reliably by deleting any message sent by the restricted admin until expiry.
     */
    public function restrictAdminMessages(int $chatId, int $targetAdminId, int $durationSec, int $actorId, string $reason = ''): array
    {
        if ($this->permissions->isOwner($targetAdminId) || $this->permissions->isChatCreator($chatId, $targetAdminId)) {
            return ['ok' => false, 'error' => 'cannot_restrict_creator'];
        }

        $safeDuration = max(3600, min($durationSec, 366 * 86400));
        $expiresAt = date('Y-m-d H:i:s', time() + $safeDuration);

        Connection::execute(
            'INSERT INTO admin_restrictions (chat_id, user_id, restricted_by, reason, expires_at, is_active)
             VALUES (?, ?, ?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE
               restricted_by = VALUES(restricted_by),
               reason = VALUES(reason),
               expires_at = VALUES(expires_at),
               is_active = 1',
            [$chatId, $targetAdminId, $actorId, $reason !== '' ? $reason : null, $expiresAt]
        );

        $this->settings->logAudit($chatId, $actorId, 'admin_msg_restricted', [
            'target_admin' => $targetAdminId,
            'duration_sec' => $safeDuration,
            'reason' => $reason,
        ]);

        return ['ok' => true, 'expires_at' => $expiresAt, 'duration_sec' => $safeDuration];
    }

    public function unrestrictAdminMessages(int $chatId, int $targetAdminId, int $actorId): void
    {
        Connection::execute(
            'UPDATE admin_restrictions SET is_active = 0 WHERE chat_id = ? AND user_id = ? AND is_active = 1',
            [$chatId, $targetAdminId]
        );
        $this->settings->logAudit($chatId, $actorId, 'admin_msg_unrestricted', ['target_admin' => $targetAdminId]);
    }

    public function isAdminMessageRestricted(int $chatId, int $userId): bool
    {
        $row = Connection::fetchOne(
            'SELECT id, expires_at FROM admin_restrictions WHERE chat_id = ? AND user_id = ? AND is_active = 1',
            [$chatId, $userId]
        );
        if ($row === null) {
            return false;
        }
        $expTs = strtotime((string) $row['expires_at']);
        if ($expTs !== false && $expTs <= time()) {
            Connection::execute('UPDATE admin_restrictions SET is_active = 0 WHERE id = ?', [(int) $row['id']]);
            return false;
        }
        return true;
    }

    /**
     * Enforces timed admin message lock if an admin is currently restricted.
     */
    public function enforceAdminMessageLock(int $chatId, int $userId, int $messageId): bool
    {
        if (!$this->settings->isFeatureEnabled($chatId, 'admin_timed_msg_lock')) {
            return false;
        }
        if (!$this->isAdminMessageRestricted($chatId, $userId)) {
            return false;
        }
        $this->api->deleteMessage($chatId, $messageId);
        return true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRestrictedAdmins(int $chatId): array
    {
        return Connection::fetchAll(
            'SELECT ar.user_id, ar.expires_at, ar.reason, u.first_name, u.username
             FROM admin_restrictions ar
             LEFT JOIN users u ON u.user_id = ar.user_id
             WHERE ar.chat_id = ? AND ar.is_active = 1 AND ar.expires_at > NOW()
             ORDER BY ar.expires_at ASC',
            [$chatId]
        );
    }
}
