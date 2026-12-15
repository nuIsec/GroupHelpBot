<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Database;

use AegisGuard\Bot\Config\Env;
use PDO;
use PDOException;
use RuntimeException;

/**
 * PDO MySQL Connection Manager with prepared statements and utf8mb4 enforcement.
 */
final class Connection
{
    private static ?PDO $pdo = null;

    public static function get(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $host = Env::get('DB_HOST', '127.0.0.1');
        $port = Env::get('DB_PORT', '3306');
        $dbName = Env::get('DB_DATABASE', 'aegisguard_bot');
        $user = Env::get('DB_USERNAME', 'root');
        $pass = Env::get('DB_PASSWORD', '');
        $charset = Env::get('DB_CHARSET', 'utf8mb4');

        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $host, $port, $dbName, $charset);

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES {$charset} COLLATE utf8mb4_unicode_ci",
        ];

        try {
            self::$pdo = new PDO($dsn, $user, $pass, $options);
        } catch (PDOException $e) {
            throw new RuntimeException('Database connection failed: ' . $e->getMessage(), 0, $e);
        }

        return self::$pdo;
    }

    public static function reset(): void
    {
        self::$pdo = null;
    }

    /**
     * Execute a parameterized SELECT returning all rows.
     *
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public static function fetchAll(string $sql, array $params = []): array
    {
        $stmt = self::prepareAndExecute($sql, $params);
        $rows = $stmt->fetchAll();
        return is_array($rows) ? $rows : [];
    }

    /**
     * Execute a parameterized SELECT returning a single row or null.
     *
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public static function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = self::prepareAndExecute($sql, $params);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * Execute a parameterized INSERT/UPDATE/DELETE and return affected row count.
     *
     * @param array<int|string, mixed> $params
     */
    public static function execute(string $sql, array $params = []): int
    {
        $stmt = self::prepareAndExecute($sql, $params);
        return $stmt->rowCount();
    }

    public static function lastInsertId(): string
    {
        return self::get()->lastInsertId();
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private static function prepareAndExecute(string $sql, array $params): \PDOStatement
    {
        $stmt = self::get()->prepare($sql);
        foreach ($params as $key => $val) {
            $param = is_int($key) ? $key + 1 : $key;
            $type = match (true) {
                is_int($val) => PDO::PARAM_INT,
                is_bool($val) => PDO::PARAM_BOOL,
                $val === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($param, $val, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    /**
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    public static function transaction(callable $callback): mixed
    {
        $pdo = self::get();
        $pdo->beginTransaction();
        try {
            $result = $callback($pdo);
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
