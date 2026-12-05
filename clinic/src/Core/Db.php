<?php
declare(strict_types=1);

namespace Clinic\Core;

use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * One PDO connection per request for MySQL, SQLite or PostgreSQL, built from config/database.php.
 * Prepared statements only: values are always bound. Table and column names given to insert()/update()
 * are checked against /^[a-z_][a-z0-9_]*$/ because identifiers cannot be bound.
 */
final class Db
{
    public readonly string $driver;

    public function __construct(private PDO $pdo, string $driver)
    {
        $this->driver = $driver;
    }

    /** @param array<string,mixed> $c the array returned by config/database.php */
    public static function connect(array $c): self
    {
        $driver = (string)($c['driver'] ?? '');
        $opts = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        switch ($driver) {
            case 'mysql':
                $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'] ?? 'localhost', (int)($c['port'] ?? 3306), $c['name'] ?? '');
                $pdo = new PDO($dsn, (string)($c['user'] ?? ''), (string)($c['password'] ?? ''), $opts);
                $pdo->exec("SET time_zone = '+00:00', sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY,NO_ZERO_DATE,NO_ZERO_IN_DATE'");
                break;
            case 'pgsql':
                $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $c['host'] ?? 'localhost', (int)($c['port'] ?? 5432), $c['name'] ?? '');
                $pdo = new PDO($dsn, (string)($c['user'] ?? ''), (string)($c['password'] ?? ''), $opts);
                $pdo->exec("SET TIME ZONE 'UTC'");
                $pdo->exec("SET client_encoding = 'UTF8'");
                break;
            case 'sqlite':
                $path = (string)($c['path'] ?? '');
                if ($path === '') {
                    throw new RuntimeException('config/database.php: sqlite needs "path"');
                }
                $pdo = new PDO('sqlite:' . $path, null, null, $opts);
                $pdo->exec('PRAGMA foreign_keys = ON');
                $pdo->exec('PRAGMA busy_timeout = 5000');
                break;
            default:
                throw new RuntimeException('config/database.php: unknown driver');
        }
        return new self($pdo, $driver);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** @param list<mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return $st;
    }

    /** @param list<mixed> $params @return list<array<string,mixed>> */
    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /** @param list<mixed> $params @return array<string,mixed>|null */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** @param list<mixed> $params */
    public function value(string $sql, array $params = []): mixed
    {
        $v = $this->run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    /** @param array<string,mixed> $row @return int the new id */
    public function insert(string $table, array $row): int
    {
        $this->ident($table);
        $cols = array_keys($row);
        foreach ($cols as $c) {
            $this->ident((string)$c);
        }
        $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')';
        if ($this->driver === 'pgsql') {
            return (int)$this->value($sql . ' RETURNING id', array_values($row));
        }
        $this->run($sql, array_values($row));
        return (int)$this->pdo->lastInsertId();
    }

    /** @param array<string,mixed> $set @param array<string,mixed> $where equality only, AND-ed. @return int rows changed */
    public function update(string $table, array $set, array $where): int
    {
        $this->ident($table);
        if ($set === [] || $where === []) {
            throw new RuntimeException('update() needs SET and WHERE');
        }
        $s = [];
        foreach (array_keys($set) as $c) {
            $s[] = $this->ident((string)$c) . ' = ?';
        }
        $w = [];
        foreach ($where as $c => $v) {
            $w[] = $this->ident((string)$c) . ($v === null ? ' IS NULL' : ' = ?');
        }
        $params = array_merge(array_values($set), array_values(array_filter($where, static fn($v) => $v !== null)));
        return $this->run('UPDATE ' . $table . ' SET ' . implode(', ', $s) . ' WHERE ' . implode(' AND ', $w), $params)->rowCount();
    }

    /** Run $fn inside a transaction; commit on return, roll back and rethrow on any exception. */
    public function transaction(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $r = $fn($this);
            $this->pdo->commit();
            return $r;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Escape % _ \ so user text can sit inside LIKE ? ESCAPE '\'. */
    public static function likeEscape(string $s): string
    {
        return addcslashes($s, '%_\\');
    }

    private function ident(string $name): string
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/', $name)) {
            throw new RuntimeException('Bad SQL identifier');
        }
        return $name;
    }
}
