<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Services;

use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\Security\InputValidator;
use AegisGuard\Bot\Telegram\ApiClient;

/**
 * Multi-Group Federation Network (inspired by MissRose Federation architecture):
 * Link multiple groups into one trust network so a Federation Ban applies across all connected chats.
 */
final class FederationService
{
    public function __construct(private readonly ApiClient $api)
    {
    }

    public function createFederation(string $name, int $ownerId): string
    {
        $fedId = bin2hex(random_bytes(8));
        Connection::execute(
            'INSERT INTO federations (fed_id, fed_name, owner_id) VALUES (?, ?, ?)',
            [$fedId, mb_substr($name, 0, 255, 'UTF-8'), $ownerId]
        );
        Connection::execute(
            'INSERT INTO fed_admins (fed_id, user_id, promoted_by) VALUES (?, ?, ?)',
            [$fedId, $ownerId, $ownerId]
        );
        return $fedId;
    }

    public function deleteFederation(string $fedId, int $actorId): bool
    {
        $fed = Connection::fetchOne('SELECT owner_id FROM federations WHERE fed_id = ?', [$fedId]);
        if ($fed === null || (int) $fed['owner_id'] !== $actorId) {
            return false;
        }
        Connection::execute('DELETE FROM federations WHERE fed_id = ?', [$fedId]);
        return true;
    }

    public function joinFederation(int $chatId, string $fedId): bool
    {
        $fed = Connection::fetchOne('SELECT fed_id FROM federations WHERE fed_id = ?', [$fedId]);
        if ($fed === null) {
            return false;
        }
        Connection::execute(
            'INSERT INTO fed_chats (fed_id, chat_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE fed_id = VALUES(fed_id)',
            [$fedId, $chatId]
        );
        return true;
    }

    public function leaveFederation(int $chatId): void
    {
        Connection::execute('DELETE FROM fed_chats WHERE chat_id = ?', [$chatId]);
    }

    public function getChatFederationId(int $chatId): ?string
    {
        $row = Connection::fetchOne('SELECT fed_id FROM fed_chats WHERE chat_id = ?', [$chatId]);
        return $row !== null ? (string) $row['fed_id'] : null;
    }

    public function isFedAdmin(string $fedId, int $userId): bool
    {
        $fed = Connection::fetchOne('SELECT owner_id FROM federations WHERE fed_id = ?', [$fedId]);
        if ($fed !== null && (int) $fed['owner_id'] === $userId) {
            return true;
        }
        $row = Connection::fetchOne('SELECT user_id FROM fed_admins WHERE fed_id = ? AND user_id = ?', [$fedId, $userId]);
        return $row !== null;
    }

    public function promoteFedAdmin(string $fedId, int $targetId, int $actorId): bool
    {
        $fed = Connection::fetchOne('SELECT owner_id FROM federations WHERE fed_id = ?', [$fedId]);
        if ($fed === null || (int) $fed['owner_id'] !== $actorId) {
            return false;
        }
        Connection::execute(
            'INSERT IGNORE INTO fed_admins (fed_id, user_id, promoted_by) VALUES (?, ?, ?)',
            [$fedId, $targetId, $actorId]
        );
        return true;
    }

    public function demoteFedAdmin(string $fedId, int $targetId, int $actorId): bool
    {
        $fed = Connection::fetchOne('SELECT owner_id FROM federations WHERE fed_id = ?', [$fedId]);
        if ($fed === null || (int) $fed['owner_id'] !== $actorId) {
            return false;
        }
        Connection::execute('DELETE FROM fed_admins WHERE fed_id = ? AND user_id = ?', [$fedId, $targetId]);
        return true;
    }

    public function fedBan(string $fedId, int $targetId, int $actorId, string $reason = ''): int
    {
        Connection::execute(
            'INSERT INTO fed_bans (fed_id, user_id, banned_by, reason) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE banned_by = VALUES(banned_by), reason = VALUES(reason)',
            [$fedId, $targetId, $actorId, $reason !== '' ? $reason : null]
        );

        $chats = Connection::fetchAll('SELECT chat_id FROM fed_chats WHERE fed_id = ?', [$fedId]);
        $enforced = 0;
        foreach ($chats as $row) {
            $res = $this->api->banChatMember((int) $row['chat_id'], $targetId);
            if (!empty($res['ok'])) {
                $enforced++;
            }
        }
        return $enforced;
    }

    public function fedUnban(string $fedId, int $targetId): int
    {
        Connection::execute('DELETE FROM fed_bans WHERE fed_id = ? AND user_id = ?', [$fedId, $targetId]);
        $chats = Connection::fetchAll('SELECT chat_id FROM fed_chats WHERE fed_id = ?', [$fedId]);
        $unbanned = 0;
        foreach ($chats as $row) {
            $res = $this->api->unbanChatMember((int) $row['chat_id'], $targetId, true);
            if (!empty($res['ok'])) {
                $unbanned++;
            }
        }
        return $unbanned;
    }

    public function checkFedBanOnChat(int $chatId, int $userId): ?array
    {
        $fedId = $this->getChatFederationId($chatId);
        if ($fedId === null) {
            return null;
        }
        return Connection::fetchOne(
            'SELECT fb.*, f.fed_name FROM fed_bans fb INNER JOIN federations f ON f.fed_id = fb.fed_id WHERE fb.fed_id = ? AND fb.user_id = ?',
            [$fedId, $userId]
        );
    }

    public function formatFedInfo(string $fedId): string
    {
        $fed = Connection::fetchOne('SELECT * FROM federations WHERE fed_id = ?', [$fedId]);
        if ($fed === null) {
            return 'Federation not found.';
        }
        $chatCnt = Connection::fetchOne('SELECT COUNT(*) AS cnt FROM fed_chats WHERE fed_id = ?', [$fedId]);
        $banCnt = Connection::fetchOne('SELECT COUNT(*) AS cnt FROM fed_bans WHERE fed_id = ?', [$fedId]);
        $admCnt = Connection::fetchOne('SELECT COUNT(*) AS cnt FROM fed_admins WHERE fed_id = ?', [$fedId]);

        return "🌐 <b>Federation Info</b>\n"
            . "• Name: <b>" . InputValidator::escapeHtml((string) $fed['fed_name']) . "</b>\n"
            . "• ID: <code>{$fedId}</code>\n"
            . "• Owner: <code>{$fed['owner_id']}</code>\n"
            . "• Connected Chats: <b>" . ($chatCnt['cnt'] ?? 0) . "</b>\n"
            . "• Admins: <b>" . ($admCnt['cnt'] ?? 0) . "</b>\n"
            . "• Fed Bans: <b>" . ($banCnt['cnt'] ?? 0) . "</b>";
    }
}
