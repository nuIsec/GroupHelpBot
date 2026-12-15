<?php

declare(strict_types=1);

/**
 * AegisGuard CLI Administration & Maintenance Tool.
 * Usage:
 *   php cli.php migrate
 *   php cli.php set-webhook
 *   php cli.php delete-webhook
 *   php cli.php sync-commands
 *   php cli.php health
 *   php cli.php features-count
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/autoload.php';

use AegisGuard\Bot\Config\BotCommands;
use AegisGuard\Bot\Config\Env;
use AegisGuard\Bot\Config\FeatureRegistry;
use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\Database\Migrator;
use AegisGuard\Bot\I18n\Translator;
use AegisGuard\Bot\Telegram\ApiClient;

Env::load(__DIR__ . '/.env');
$command = $argv[1] ?? 'help';

switch ($command) {
    case 'migrate':
        $count = Migrator::migrate(__DIR__ . '/database/schema.sql');
        echo "Migrated {$count} SQL statements successfully.\n";
        break;

    case 'set-webhook':
        $url = Env::get('WEBHOOK_URL', '');
        if ($url === '') {
            fwrite(STDERR, "WEBHOOK_URL is empty in .env\n");
            exit(1);
        }
        $api = new ApiClient();
        $res = $api->setWebhook($url, Env::get('WEBHOOK_SECRET', ''));
        $cmdRes = BotCommands::syncAll($api);
        echo json_encode([
            'webhook' => $res,
            'commands' => $cmdRes,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        break;

    case 'delete-webhook':
        $api = new ApiClient();
        $res = $api->deleteWebhook(false);
        echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        break;

    case 'sync-commands':
        $api = new ApiClient();
        $res = BotCommands::syncAll($api);
        echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        break;

    case 'features-count':
        $total = FeatureRegistry::countTotal();
        echo "Total registered features: {$total}\n";
        foreach (FeatureRegistry::all() as $key => $cat) {
            echo sprintf("  - %-24s : %d features\n", $key, count($cat['features']));
        }
        break;

    case 'health':
        $dbOk = false;
        try {
            Connection::get()->query('SELECT 1');
            $dbOk = true;
        } catch (\Throwable $e) {
            echo "DB Error: {$e->getMessage()}\n";
        }
        echo json_encode([
            'php_version' => PHP_VERSION,
            'database_ok' => $dbOk,
            'features_total' => FeatureRegistry::countTotal(),
            'languages' => array_keys(Translator::LANGUAGES),
        ], JSON_PRETTY_PRINT) . "\n";
        break;

    default:
        echo "AegisGuard CLI\n";
        echo "Commands: migrate | set-webhook | delete-webhook | sync-commands | features-count | health\n";
        break;
}
