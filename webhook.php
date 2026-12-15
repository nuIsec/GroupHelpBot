<?php

declare(strict_types=1);

/**
 * AegisGuard Telegram Bot — Self-Configuring HTTPS Webhook Entry Point.
 *
 * - Automatically reads BOT_TOKEN, WEBHOOK_URL, and WEBHOOK_SECRET from .env
 *   and registers the Telegram Webhook (plus bot commands) on GET or auto-bootstrap
 *   with zero manual cURL commands required.
 * - Strictly processes Telegram Bot API POST updates with secret-token verification.
 * - No website UI is served.
 */

require_once __DIR__ . '/autoload.php';

use AegisGuard\Bot\BotApplication;
use AegisGuard\Bot\Config\BotCommands;
use AegisGuard\Bot\Config\Env;
use AegisGuard\Bot\Database\Migrator;
use AegisGuard\Bot\Telegram\ApiClient;

Env::load(__DIR__ . '/.env');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Automatic Webhook Setup & Diagnostics on GET (reads everything from .env automatically)
if ($method === 'GET' || $method === 'HEAD') {
    header('Content-Type: application/json; charset=utf-8');

    $token = Env::get('BOT_TOKEN', '');
    if ($token === '') {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'BOT_TOKEN is not configured in .env']);
        exit;
    }

    $webhookUrl = Env::get('WEBHOOK_URL', '');
    if ($webhookUrl === '' && !empty($_SERVER['HTTP_HOST'])) {
        $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '/webhook.php');
        $webhookUrl = 'https://' . $_SERVER['HTTP_HOST'] . $scriptName;
    }

    if ($webhookUrl === '' || !str_starts_with($webhookUrl, 'https://')) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'HTTPS webhook target is not configured in .env']);
        exit;
    }

    $secret = Env::get('WEBHOOK_SECRET', '');
    if ($secret === '') {
        $secret = hash_hmac('sha256', $webhookUrl, $token);
    }

    try {
        Migrator::ensureSchema(__DIR__ . '/database/schema.sql');
        $api = new ApiClient($token);
        $info = $api->request('getWebhookInfo');
        $currentUrl = (string) ($info['result']['url'] ?? '');
        $forceRefresh = isset($_GET['refresh']) && $_GET['refresh'] === '1';

        $webhookResult = null;
        $commandsResult = null;

        if (Env::getBool('AUTO_SETUP_WEBHOOK', true) && ($currentUrl !== $webhookUrl || $forceRefresh)) {
            $webhookResult = $api->setWebhook($webhookUrl, $secret);
            $commandsResult = BotCommands::syncAll($api);
            $info = $api->request('getWebhookInfo');
        } elseif (Env::getBool('AUTO_SETUP_WEBHOOK', true)) {
            $existingCmds = $api->getMyCommands();
            if (empty($existingCmds['result']) || !is_array($existingCmds['result'])) {
                $commandsResult = BotCommands::syncAll($api);
            }
        }

        // Domain-masked response: never disclose the hosting domain or webhook URL
        echo json_encode([
            'ok' => true,
            'service' => 'AegisGuard Telegram Bot Webhook',
            'auto_configured' => $webhookResult !== null,
            'webhook_active' => !empty($info['result']['url']),
            'webhook_set_ok' => $webhookResult['ok'] ?? true,
            'commands_synced' => $commandsResult['ok'] ?? false,
            'admin_commands_synced' => $commandsResult['admin_scope_ok'] ?? false,
            'commands_count' => $commandsResult['command_count'] ?? 0,
            'pending_update_count' => (int) ($info['result']['pending_update_count'] ?? 0),
        ], JSON_PRETTY_PRINT);
    } catch (\Throwable $e) {
        error_log('[AegisGuard Webhook Setup Error] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Webhook setup failed. Verify BOT_TOKEN, DB, and HTTPS settings in .env.']);
    }
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'Method Not Allowed']);
    exit;
}

$expectedSecret = Env::get('WEBHOOK_SECRET', '');
if ($expectedSecret === '' && Env::get('BOT_TOKEN', '') !== '' && Env::get('WEBHOOK_URL', '') !== '') {
    $expectedSecret = hash_hmac('sha256', Env::get('WEBHOOK_URL', ''), Env::get('BOT_TOKEN', ''));
}

if ($expectedSecret !== '') {
    $providedSecret = (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
    if ($providedSecret === '' || !hash_equals($expectedSecret, $providedSecret)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Forbidden']);
        exit;
    }
}

$rawBody = file_get_contents('php://input');
if (!is_string($rawBody) || $rawBody === '') {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'Empty payload']);
    exit;
}

$update = json_decode($rawBody, true);
if (!is_array($update) || !isset($update['update_id'])) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'Invalid update payload']);
    exit;
}

ignore_user_abort(true);
@set_time_limit(60);

$fastResponse = Env::getBool('FAST_WEBHOOK_RESPONSE', false);
if ($fastResponse && function_exists('fastcgi_finish_request')) {
    http_response_code(200);
    header('Content-Type: application/json');
    echo json_encode(['ok' => true]);
    fastcgi_finish_request();
}

try {
    Migrator::ensureSchema(__DIR__ . '/database/schema.sql');
    $app = new BotApplication(__DIR__);
    $app->handleUpdate($update);
} catch (\Throwable $e) {
    error_log('[AegisGuard Webhook Error] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
}

if (!$fastResponse || !function_exists('fastcgi_finish_request')) {
    http_response_code(200);
    header('Content-Type: application/json');
    echo json_encode(['ok' => true]);
}
