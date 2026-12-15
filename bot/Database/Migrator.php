<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Database;

use AegisGuard\Bot\Config\Env;
use PDO;
use RuntimeException;

/**
 * Runs database/schema.sql safely, creating the MySQL database if missing.
 */
final class Migrator
{
    public static function migrate(string $schemaPath): int
    {
        if (!is_file($schemaPath) || !is_readable($schemaPath)) {
            throw new RuntimeException("Schema file not found: {$schemaPath}");
        }

        $host = Env::get('DB_HOST', '127.0.0.1');
        $port = Env::get('DB_PORT', '3306');
        $dbName = Env::get('DB_DATABASE', 'aegisguard_bot');
        $user = Env::get('DB_USERNAME', 'root');
        $pass = Env::get('DB_PASSWORD', '');
        $charset = Env::get('DB_CHARSET', 'utf8mb4');

        if (!preg_match('/^[a-zA-Z0-9_]+$/', $dbName)) {
            throw new RuntimeException('Invalid database name in DB_DATABASE.');
        }

        $bootstrapPdo = new PDO(
            sprintf('mysql:host=%s;port=%s;charset=%s', $host, $port, $charset),
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $bootstrapPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        $pdo = Connection::get();
        $sql = file_get_contents($schemaPath);
        if ($sql === false) {
            throw new RuntimeException("Unable to read schema file: {$schemaPath}");
        }

        // Split SQL statements cleanly while skipping comments
        $lines = preg_split('/\R/', $sql) ?: [];
        $cleanLines = [];
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if (str_starts_with($trimmed, '--')) {
                continue;
            }
            $cleanLines[] = $line;
        }

        $rawStatements = preg_split('/;\s*(?:\R|$)/', implode("\n", $cleanLines)) ?: [];
        $statements = array_filter(
            array_map('trim', $rawStatements),
            static fn(string $stmt): bool => $stmt !== ''
        );

        $count = 0;
        foreach ($statements as $statement) {
            $pdo->exec($statement);
            $count++;
        }

        return $count;
    }

    /**
     * Ensures newly introduced tables exist if code was deployed before re-running migrate.php.
     */
    public static function ensureSchema(string $schemaPath): void
    {
        $required = ['chat_settings', 'admin_snapshots', 'auto_interactions', 'pending_group_notices'];
        $pdo = Connection::get();
        foreach ($required as $table) {
            $stmt = $pdo->query("SHOW TABLES LIKE '{$table}'");
            $found = $stmt !== false ? $stmt->fetchColumn() : false;
            if ($found === false) {
                self::migrate($schemaPath);
                return;
            }
        }
    }
}
