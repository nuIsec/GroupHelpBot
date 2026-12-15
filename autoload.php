<?php

declare(strict_types=1);

/**
 * Zero-dependency PSR-4 Autoloader for AegisGuard\Bot.
 * Allows running the bot without needing `composer install`,
 * while remaining 100% compatible with Composer's vendor/autoload.php.
 */

$composerAutoload = __DIR__ . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require_once $composerAutoload;
    return;
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'AegisGuard\\Bot\\';
    $baseDir = __DIR__ . '/bot/';

    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }

    $relativeClass = substr($class, $len);
    $file = $baseDir . str_replace('\\', '/', $relativeClass) . '.php';

    if (is_file($file)) {
        require_once $file;
    }
});
