<?php

declare(strict_types=1);

/**
 * AegisGuard Database Table Installer using AegisGuard\Bot\Database\Migrator.
 *
 * - Run via CLI: `php migrate.php`
 * - Or run securely over HTTPS with the WEBHOOK_SECRET header or `?secret=...`
 *   when CLI shell access is unavailable on shared PHP hosting.
 */

require_once __DIR__ . '/autoload.php';

use AegisGuard\Bot\Config\Env;
use AegisGuard\Bot\Database\Migrator;

Env::load(__DIR__ . '/.env');

if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    $expectedSecret = Env::get('WEBHOOK_SECRET', '');
    $provided = (string) ($_SERVER['HTTP_X_MIGRATE_SECRET'] ?? $_GET['secret'] ?? '');

    if ($expectedSecret === '' || $provided === '' || !hash_equals($expectedSecret, $provided)) {
        http_response_code(403);
        echo json_encode([
            'ok' => false,
            'error' => 'Forbidden. Set WEBHOOK_SECRET in .env and pass ?secret=... or run php migrate.php via CLI.',
        ]);
        exit;
    }
}

try {
    $count = Migrator::migrate(__DIR__ . '/database/schema.sql');
    $msg = "Migrated {$count} SQL statements successfully.";
    if (PHP_SAPI === 'cli') {
        echo $msg . "\n";
    } else {
        echo json_encode(['ok' => true, 'statements_executed' => $count, 'message' => $msg]);
    }
} catch (\Throwable $e) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
    error_log('[AegisGuard Migrate Error] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Database migration failed. Check DB settings in .env.']);
}
