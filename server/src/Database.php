<?php
declare(strict_types=1);

namespace Zimamoto;

use PDO;
use PDOStatement;

/**
 * Database connection and lightweight schema migration.
 * Supports SQLite (default) and MySQL/MariaDB (DB_DRIVER=mysql).
 */
final class Database
{
    private static ?PDO $pdo = null;
    /** @var array<string, mixed> */
    private static array $config = [];

    /** @param array<string, mixed> $config */
    public static function init(array $config): void
    {
        self::$config = $config;
    }

    public static function driver(): string
    {
        return (self::$config['db_driver'] ?? 'sqlite') === 'mysql' ? 'mysql' : 'sqlite';
    }

    public static function isMysql(): bool
    {
        return self::driver() === 'mysql';
    }

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }
        return self::isMysql() ? self::connectMysql() : self::connectSqlite();
    }

    private static function connectSqlite(): PDO
    {
        $dbPath = (string) (self::$config['db_path'] ?? '');
        $dir = dirname($dbPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $fresh = !is_file($dbPath);
        $pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        self::$pdo = $pdo;
        if ($fresh || !self::hasTable('users') || !self::hasTable('rate_limits') || !self::hasColumn('attempt_answers', 'correct_answer')) {
            self::migrate($pdo);
        }
        return $pdo;
    }

    private static function connectMysql(): PDO
    {
        if (!extension_loaded('pdo_mysql')) {
            throw new \RuntimeException('The PHP pdo_mysql extension is not enabled. Enable it in php.ini and restart the API server.');
        }
        $host = (string) (self::$config['db_host'] ?? '127.0.0.1');
        $port = (int) (self::$config['db_port'] ?? 4000);
        $name = (string) (self::$config['db_name'] ?? 'zimamoto');
        if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
            throw new \RuntimeException('DB_NAME may only contain letters, digits and underscores.');
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => true,
            PDO::ATTR_STATEMENT_CLASS => [TiDBStatement::class],
        ];

        $caPath = (string) (self::$config['db_ssl_ca'] ?? '/etc/ssl/certs/ca-certificates.crt');
        if ($caPath !== '' && file_exists($caPath)) {
            $options[PDO::MYSQL_ATTR_SSL_CA] = $caPath;
        }

        $pdo = new PDO(
            "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
            (string) (self::$config['db_user'] ?? 'root'),
            (string) (self::$config['db_password'] ?? ''),
            $options
        );

        $pdo->exec("SET SESSION sql_mode=(SELECT REPLACE(@@sql_mode,'ONLY_FULL_GROUP_BY',''))");
        self::$pdo = $pdo;

        $bootFlag = sys_get_temp_dir() . '/zimamoto_schema_' . md5($host . $name) . '.ok';
        if (!is_file($bootFlag)) {
            if (!self::hasTable('users') || !self::hasTable('rate_limits') || !self::hasColumn('exams', 'settings_json') || !self::hasColumn('attempt_answers', 'correct_answer')) {
                self::migrate($pdo);
            }
            @file_put_contents($bootFlag, '1');
        }

        return $pdo;
    }

    private static function hasTable(string $name): bool
    {
        if (!self::$pdo instanceof PDO) {
            return false;
        }
        if (self::isMysql()) {
            $stmt = self::$pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
            $stmt->execute([$name]);
            return (int) $stmt->fetchColumn() > 0;
        }
        $stmt = self::$pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$name]);
        return (bool) $stmt->fetchColumn();
    }

    /** @return list<string> */
    private static function columnNames(PDO $pdo, string $table): array
    {
        if (self::isMysql()) {
            $stmt = $pdo->prepare('SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?');
            $stmt->execute([$table]);
            return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }
        return array_column($pdo->query("PRAGMA table_info({$table})")->fetchAll() ?: [], 'name');
    }

    private static function hasColumn(string $table, string $column): bool
    {
        if (!self::$pdo instanceof PDO || !self::hasTable($table)) {
            return false;
        }
        return in_array($column, self::columnNames(self::$pdo, $table), true);
    }

    public static function migrate(PDO $pdo): void
    {
        $file = self::isMysql() ? __DIR__ . '/schema.mysql.sql' : __DIR__ . '/schema.sql';
        $schema = file_get_contents($file);
        if ($schema === false) {
            throw new \RuntimeException('Missing ' . basename($file));
        }
        if (self::isMysql()) {
            $sql = preg_replace('/^\s*--.*$/m', '', $schema) ?? $schema;
            $sql = preg_replace('/,\s*(?:CONSTRAINT\s+`?\w+`?\s+)?FOREIGN\s+KEY\s*\([^)]+\)\s*REFERENCES\s+`?\w+`?\s*\([^)]+\)(?:\s+ON\s+(?:DELETE|UPDATE)\s+(?:CASCADE|SET\s+NULL|RESTRICT|NO\s+ACTION))*/i', '', $sql) ?? $sql;
            foreach (explode(';', $sql) as $statement) {
                $statement = trim($statement);
                if ($statement !== '') {
                    $pdo->exec($statement);
                }
            }
        } else {
            $pdo->exec($schema);
        }
        // Lightweight forward migration for databases created by earlier builds.
        if (!in_array('settings_json', self::columnNames($pdo, 'exams'), true)) {
            $pdo->exec('ALTER TABLE exams ADD COLUMN settings_json TEXT');
        }
        if (!in_array('correct_answer', self::columnNames($pdo, 'attempt_answers'), true)) {
            $pdo->exec(self::isMysql()
                ? 'ALTER TABLE attempt_answers ADD COLUMN correct_answer TEXT NOT NULL'
                : "ALTER TABLE attempt_answers ADD COLUMN correct_answer TEXT NOT NULL DEFAULT ''");
        }
    }

    /** Run a callback inside a transaction. */
    public static function transaction(callable $callback): mixed
    {
        $pdo = self::pdo();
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

    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}

/**
 * Automatically binds integer parameters (such as LIMIT and OFFSET) as PDO::PARAM_INT
 * so TiDB/MySQL never receives quoted numbers like LIMIT '100' OFFSET '0'.
 */
final class TiDBStatement extends PDOStatement
{
    protected function __construct()
    {
    }

    public function execute(?array $params = null): bool
    {
        if ($params !== null) {
            $index = 1;
            foreach ($params as $key => $val) {
                $param = is_int($key) ? $index++ : $key;
                if (is_int($val)) {
                    $this->bindValue($param, $val, PDO::PARAM_INT);
                } elseif (is_bool($val)) {
                    $this->bindValue($param, $val, PDO::PARAM_BOOL);
                } elseif ($val === null) {
                    $this->bindValue($param, null, PDO::PARAM_NULL);
                } else {
                    $this->bindValue($param, (string) $val, PDO::PARAM_STR);
                }
            }
            return parent::execute();
        }
        return parent::execute();
    }
}
