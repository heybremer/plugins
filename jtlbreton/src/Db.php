<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

use PDO;

/**
 * Thin PDO wrapper. All values are bound; identifiers come only from internal constants.
 */
final class Db
{
    private string $driver;

    public function __construct(private PDO $pdo)
    {
        $this->driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    public function driver(): string
    {
        return $this->driver;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public function all(string $sql, array $params = []): array
    {
        $stmt = $this->run($sql, $params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $rows === false ? [] : $rows;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function val(string $sql, array $params = []): mixed
    {
        $v = $this->run($sql, $params)->fetchColumn();

        return $v === false ? null : $v;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function exec(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(string $table, array $row): int
    {
        $cols = array_keys($row);
        $sql  = 'INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES (:'
            . implode(', :', $cols) . ')';
        $this->run($sql, $row);

        return (int)$this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $where
     */
    public function update(string $table, array $row, array $where): int
    {
        $set    = [];
        $params = [];
        foreach ($row as $k => $v) {
            $set[]           = $k . ' = :s_' . $k;
            $params['s_' . $k] = $v;
        }
        $cond = [];
        foreach ($where as $k => $v) {
            $cond[]            = $k . ' = :w_' . $k;
            $params['w_' . $k] = $v;
        }

        return $this->exec(
            'UPDATE ' . $table . ' SET ' . implode(', ', $set) . ' WHERE ' . implode(' AND ', $cond),
            $params
        );
    }

    /**
     * Starts a transaction unless one is already open; returns whether this call owns it.
     */
    public function begin(): bool
    {
        if ($this->pdo->inTransaction()) {
            return false;
        }

        return $this->pdo->beginTransaction();
    }

    public function commit(bool $owned): void
    {
        if ($owned && $this->pdo->inTransaction()) {
            $this->pdo->commit();
        }
    }

    public function rollBack(bool $owned): void
    {
        if ($owned && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function tableExists(string $table): bool
    {
        try {
            return $this->pdo->query('SELECT 1 FROM ' . $table . ' WHERE 1 = 0') !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    public function columnExists(string $table, string $column): bool
    {
        try {
            return $this->pdo->query('SELECT ' . $column . ' FROM ' . $table . ' WHERE 1 = 0') !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    private function run(string $sql, array $params): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        if ($stmt === false) {
            throw new \RuntimeException('SQL prepare failed');
        }
        foreach ($params as $k => $v) {
            $type = match (true) {
                is_int($v)  => PDO::PARAM_INT,
                is_bool($v) => PDO::PARAM_INT,
                $v === null => PDO::PARAM_NULL,
                default     => PDO::PARAM_STR,
            };
            $stmt->bindValue(':' . ltrim((string)$k, ':'), is_bool($v) ? (int)$v : $v, $type);
        }
        if ($stmt->execute() === false) {
            throw new \RuntimeException('SQL execute failed: ' . (string)($stmt->errorInfo()[2] ?? ''));
        }

        return $stmt;
    }
}
