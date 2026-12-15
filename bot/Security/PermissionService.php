<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Security;

use AegisGuard\Bot\Config\Env;
use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\Telegram\ApiClient;

/**
 * Hierarchical RBAC Permission Resolver:
 * Bot Owner > Global Sudo > Chat Creator > Telegram Admin > Local Moderator > VIP/Whitelisted > Member.
 */
final class PermissionService
{
    /** @var array<string, bool> */
    private array $adminCache = [];

    public function __construct(private readonly ApiClient $api)
    {
    }

    public function isOwner(int $userId): bool
    {
        $ownerId = Env::getInt('BOT_OWNER_ID', 0);
        return $ownerId > 0 && $userId === $ownerId;
    }

    public function isSudo(int $userId): bool
    {
        if ($this->isOwner($userId)) {
            return true;
        }
        $sudoIds = array_map('intval', Env::getList('BOT_SUDO_IDS'));
        if (in_array($userId, $sudoIds, true)) {
            return true;
        }
        $row = Connection::fetchOne('SELECT is_global_sudo FROM users WHERE user_id = ?', [$userId]);
        return !empty($row['is_global_sudo']);
    }

    public function isAnonymousAdminOrLinkedChannel(int $chatId, int $senderId): bool
    {
        // Telegram GroupAnonymousBot ID is 1087968824
        if ($senderId === 1087968824) {
            return true;
        }
        if ($senderId === $chatId) {
            return true;
        }
        $chat = Connection::fetchOne('SELECT linked_channel_id FROM chats WHERE chat_id = ?', [$chatId]);
        return $chat !== null && (int) ($chat['linked_channel_id'] ?? 0) === $senderId;
    }

    public function clearCache(): void
    {
        $this->adminCache = [];
    }

    public function isChatAdmin(int $chatId, int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        if ($this->isSudo($userId) || $this->isAnonymousAdminOrLinkedChannel($chatId, $userId)) {
            return true;
        }

        $cacheKey = "{$chatId}:{$userId}";
        if (isset($this->adminCache[$cacheKey])) {
            return $this->adminCache[$cacheKey];
        }

        $res = $this->api->getChatMember($chatId, $userId);
        $apiOk = !empty($res['ok']);
        $status = (string) ($res['result']['status'] ?? '');
        $isAdmin = $apiOk && in_array($status, ['creator', 'administrator'], true);

        if (!$isAdmin) {
            // Check local moderator / assigned admin promotion in DB
            $row = Connection::fetchOne(
                'SELECT role FROM chat_members WHERE chat_id = ? AND user_id = ?',
                [$chatId, $userId]
            );
            if ($row !== null && in_array($row['role'], ['creator', 'admin', 'moderator'], true)) {
                $isAdmin = true;
            } else {
                $reg = Connection::fetchOne(
                    'SELECT is_active FROM admin_registrations WHERE chat_id = ? AND user_id = ? AND is_active = 1',
                    [$chatId, $userId]
                );
                if ($reg !== null) {
                    $isAdmin = true;
                }
            }
        } else {
            // Sync role in DB
            $dbRole = $status === 'creator' ? 'creator' : 'admin';
            Connection::execute(
                'INSERT INTO chat_members (chat_id, user_id, role) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE role = VALUES(role)',
                [$chatId, $userId, $dbRole]
            );
        }

        if ($apiOk || $isAdmin) {
            $this->adminCache[$cacheKey] = $isAdmin;
        }
        return $isAdmin;
    }

    public function isChatCreator(int $chatId, int $userId): bool
    {
        if ($this->isOwner($userId)) {
            return true;
        }
        $res = $this->api->getChatMember($chatId, $userId);
        return ($res['result']['status'] ?? '') === 'creator';
    }

    public function isWhitelistedOrExempt(int $chatId, int $userId): bool
    {
        if ($this->isChatAdmin($chatId, $userId)) {
            return true;
        }
        $row = Connection::fetchOne(
            'SELECT role, is_whitelisted FROM chat_members WHERE chat_id = ? AND user_id = ?',
            [$chatId, $userId]
        );
        if ($row === null) {
            return false;
        }
        return !empty($row['is_whitelisted']) || $row['role'] === 'vip';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getManagedChatsForUser(int $userId): array
    {
        if ($this->isSudo($userId)) {
            return Connection::fetchAll(
                "SELECT chat_id, title, type, language FROM chats WHERE type IN ('group', 'supergroup', 'channel') AND is_active = 1 ORDER BY updated_at DESC LIMIT 30"
            );
        }

        return Connection::fetchAll(
            "SELECT c.chat_id, c.title, c.type, c.language
             FROM chats c
             INNER JOIN chat_members m ON m.chat_id = c.chat_id
             WHERE m.user_id = ? AND m.role IN ('creator', 'admin', 'moderator') AND c.is_active = 1
             ORDER BY c.updated_at DESC LIMIT 30",
            [$userId]
        );
    }
}
