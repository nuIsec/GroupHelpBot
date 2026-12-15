<?php

declare(strict_types=1);

/**
 * AegisGuard Telegram Bot — CLI Long Polling Runner (php poll.php).
 * Ideal for VPS, Docker, or local testing without configuring HTTPS webhooks.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/autoload.php';

use AegisGuard\Bot\BotApplication;
use AegisGuard\Bot\Config\Env;
use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\Database\Migrator;

Env::load(__DIR__ . '/.env');
Migrator::ensureSchema(__DIR__ . '/database/schema.sql');

$app = new BotApplication(__DIR__);

// Load last polling offset from MySQL
$offsetRow = Connection::fetchOne("SELECT state_value FROM bot_state WHERE state_key = 'polling_offset'");
$offset = $offsetRow !== null ? (int) $offsetRow['state_value'] : 0;
$lastHousekeeping = 0;

echo "[AegisGuard] Long polling started (offset={$offset})...\n";

while (true) {
    try {
        $res = $app->api->getUpdates($offset, 25);
        if (!empty($res['ok']) && !empty($res['result']) && is_array($res['result'])) {
            foreach ($res['result'] as $update) {
                $uid = (int) ($update['update_id'] ?? 0);
                if ($uid >= $offset) {
                    $offset = $uid + 1;
                }
                try {
                    $app->handleUpdate($update);
                } catch (\Throwable $inner) {
                    error_log('[AegisGuard Update Error] ' . $inner->getMessage());
                }
            }

            Connection::execute(
                "INSERT INTO bot_state (state_key, state_value) VALUES ('polling_offset', ?)
                 ON DUPLICATE KEY UPDATE state_value = VALUES(state_value)",
                [(string) $offset]
            );
        }

        // Periodic housekeeping every 15 seconds (CAPTCHA expiry + scheduled broadcasts)
        if ((time() - $lastHousekeeping) >= 15) {
            $app->captcha->cleanupExpired();
            $app->automation->runDueScheduledBroadcasts();
            $lastHousekeeping = time();
        }
    } catch (\Throwable $e) {
        error_log('[AegisGuard Polling Error] ' . $e->getMessage());
        sleep(3);
    }
}
