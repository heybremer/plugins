<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Portable table definitions (MySQL for the shop, SQLite for tests).
 * Types: id, int, str:N, text, dt.
 */
final class Schema
{
    public const P = 'xplugin_jtlbreton_';

    public const SETTING      = self::P . 'setting';
    public const EVENT        = self::P . 'event';
    public const TIMELINE     = self::P . 'event_timeline';
    public const OBSERVATION  = self::P . 'observation';
    public const FINDING      = self::P . 'finding';
    public const CHECK        = self::P . 'check_result';
    public const SOURCE       = self::P . 'source_status';
    public const JOB          = self::P . 'expected_job';
    public const AUDIT        = self::P . 'audit';
    public const SNAPSHOT     = self::P . 'snapshot';
    public const RUN          = self::P . 'scan_run';
    public const SCAN_FILE    = self::P . 'scan_file';
    public const REFERENCE    = self::P . 'reference';
    public const REF_FILE     = self::P . 'reference_file';
    public const CACHE        = self::P . 'cache';
    public const LOCK         = self::P . 'lock';

    /**
     * @return array<string, array{cols: array<string, string>, pk?: string[], idx?: array<string, string[]>}>
     */
    public static function tables(): array
    {
        return [
            self::SETTING     => ['cols' => ['k' => 'str:64', 'v' => 'text'], 'pk' => ['k']],
            self::EVENT       => [
                'cols' => [
                    'id'            => 'id',
                    'dedupe_key'    => 'str:190',
                    'rule_id'       => 'str:64',
                    'severity'      => 'str:16',
                    'title'         => 'str:255',
                    'source'        => 'str:64',
                    'source_known'  => 'int',
                    'record_count'  => 'int',
                    'status'        => 'str:16',
                    'status_reason' => 'text',
                    'status_by'     => 'str:128',
                    'status_at'     => 'dt',
                    'owner'         => 'str:128',
                    'first_seen'    => 'dt',
                    'last_seen'     => 'dt',
                    'occurrences'   => 'int',
                    'last_obs_id'   => 'int',
                    'investigation' => 'text',
                    'details'       => 'text',
                    'notified'      => 'int',
                ],
                'idx'  => ['dk' => ['dedupe_key', 'status'], 'st' => ['status', 'severity']],
            ],
            self::TIMELINE    => [
                'cols' => ['id' => 'id', 'event_id' => 'int', 'ts' => 'dt', 'label' => 'str:255', 'data' => 'text'],
                'idx'  => ['ev' => ['event_id', 'ts']],
            ],
            self::OBSERVATION => [
                'cols' => [
                    'id'     => 'id',
                    'kind'   => 'str:32',
                    'ts'     => 'dt',
                    'actor'  => 'str:128',
                    'ip'     => 'str:64',
                    'source' => 'str:64',
                    'scope'  => 'str:32',
                    'volume' => 'int',
                    'data'   => 'text',
                ],
                'idx'  => ['kt' => ['kind', 'ts'], 'at' => ['actor', 'ts'], 'ts' => ['ts']],
            ],
            self::FINDING     => [
                'cols' => [
                    'id'          => 'id',
                    'dedupe_key'  => 'str:190',
                    'check_id'    => 'str:64',
                    'severity'    => 'str:16',
                    'component'   => 'str:255',
                    'action'      => 'str:255',
                    'evidence'    => 'text',
                    'why'         => 'text',
                    'verify'      => 'text',
                    'advisory'    => 'text',
                    'status'      => 'str:16',
                    'owner'       => 'str:128',
                    'reason'      => 'text',
                    'first_seen'  => 'dt',
                    'last_seen'   => 'dt',
                    'resolved_at' => 'dt',
                ],
                'idx'  => ['dk' => ['dedupe_key'], 'ck' => ['check_id', 'status']],
            ],
            self::CHECK       => [
                'cols' => [
                    'check_id'    => 'str:64',
                    'label'       => 'str:255',
                    'weight'      => 'int',
                    'applicable'  => 'int',
                    'measured'    => 'int',
                    'passed'      => 'int',
                    'measured_at' => 'dt',
                    'note'        => 'text',
                ],
                'pk'   => ['check_id'],
            ],
            self::SOURCE      => [
                'cols' => [
                    'source'        => 'str:64',
                    'label'         => 'str:255',
                    'status'        => 'str:24',
                    'last_ok'       => 'dt',
                    'last_attempt'  => 'dt',
                    'coverage_from' => 'dt',
                    'coverage_to'   => 'dt',
                    'note'          => 'text',
                ],
                'pk'   => ['source'],
            ],
            self::JOB         => [
                'cols' => [
                    'id'             => 'id',
                    'name'           => 'str:128',
                    'source'         => 'str:64',
                    'scope'          => 'str:32',
                    'weekdays'       => 'str:16',
                    'time_from'      => 'str:5',
                    'time_to'        => 'str:5',
                    'max_volume'     => 'int',
                    'window_minutes' => 'int',
                    'active'         => 'int',
                    'created_by'     => 'str:128',
                    'created_at'     => 'dt',
                ],
            ],
            self::AUDIT       => [
                'cols' => [
                    'id'     => 'id',
                    'ts'     => 'dt',
                    'actor'  => 'str:128',
                    'action' => 'str:64',
                    'target' => 'str:255',
                    'detail' => 'text',
                ],
                'idx'  => ['ts' => ['ts']],
            ],
            self::SNAPSHOT    => ['cols' => ['k' => 'str:64', 'v' => 'text', 'updated' => 'dt'], 'pk' => ['k']],
            self::RUN         => [
                'cols' => [
                    'id'        => 'id',
                    'kind'      => 'str:32',
                    'status'    => 'str:16',
                    'cursor'    => 'text',
                    'started'   => 'dt',
                    'heartbeat' => 'dt',
                    'finished'  => 'dt',
                    'stats'     => 'text',
                ],
                'idx'  => ['ks' => ['kind', 'status']],
            ],
            self::SCAN_FILE   => [
                'cols' => [
                    'run_id' => 'int',
                    'scope'  => 'str:128',
                    'n'      => 'int',
                    'path'   => 'str:512',
                    'hash'   => 'str:64',
                ],
                'idx'  => ['rs' => ['run_id', 'scope', 'n']],
            ],
            self::REFERENCE   => [
                'cols' => [
                    'id'          => 'id',
                    'scope'       => 'str:128',
                    'version'     => 'str:64',
                    'status'      => 'str:16',
                    'approved_by' => 'str:128',
                    'approved_at' => 'dt',
                    'reason'      => 'text',
                    'run_id'      => 'int',
                    'file_count'  => 'int',
                ],
                'idx'  => ['ss' => ['scope', 'status']],
            ],
            self::REF_FILE    => [
                'cols' => ['ref_id' => 'int', 'path' => 'str:512', 'hash' => 'str:64'],
                'idx'  => ['rf' => ['ref_id']],
            ],
            self::CACHE       => [
                'cols' => ['k' => 'str:190', 'v' => 'text', 'fetched_at' => 'dt', 'ok' => 'int'],
                'pk'   => ['k'],
            ],
            self::LOCK        => [
                'cols' => ['name' => 'str:32', 'owner' => 'str:64', 'heartbeat' => 'dt'],
                'pk'   => ['name'],
            ],
        ];
    }

    /**
     * @return string[]
     */
    public static function createStatements(string $driver): array
    {
        $out = [];
        foreach (self::tables() as $table => $def) {
            $cols = [];
            foreach ($def['cols'] as $name => $type) {
                $cols[] = $name . ' ' . self::type($type, $driver);
            }
            if (!empty($def['pk'])) {
                $cols[] = 'PRIMARY KEY (' . implode(', ', $def['pk']) . ')';
            }
            $sql = 'CREATE TABLE IF NOT EXISTS ' . $table . ' (' . implode(', ', $cols) . ')';
            if ($driver === 'mysql') {
                $sql .= ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
            }
            $out[] = $sql;
            foreach ($def['idx'] ?? [] as $idx => $idxCols) {
                $name = 'jb_' . substr($table, strlen(self::P)) . '_' . $idx;
                if ($driver === 'mysql') {
                    $parts = array_map(
                        static fn(string $c): string => in_array($def['cols'][$c], ['text', 'str:512'], true)
                            ? $c . '(190)'
                            : $c,
                        $idxCols
                    );
                    $out[] = 'ALTER TABLE ' . $table . ' ADD INDEX ' . $name . ' (' . implode(', ', $parts) . ')';
                } else {
                    $out[] = 'CREATE INDEX IF NOT EXISTS ' . $name . ' ON ' . $table
                        . ' (' . implode(', ', $idxCols) . ')';
                }
            }
        }

        return $out;
    }

    public static function install(Db $db): void
    {
        foreach (self::createStatements($db->driver()) as $sql) {
            try {
                $db->exec($sql);
            } catch (\Throwable $e) {
                if (!str_contains($sql, 'ADD INDEX')) {
                    throw $e;
                }
            }
        }
        $db->exec('DELETE FROM ' . self::LOCK . ' WHERE name = :n', ['n' => 'scan']);
        $db->insert(self::LOCK, ['name' => 'scan', 'owner' => null, 'heartbeat' => null]);
    }

    /**
     * @return string[]
     */
    public static function dropStatements(): array
    {
        return array_map(static fn(string $t): string => 'DROP TABLE IF EXISTS ' . $t, array_keys(self::tables()));
    }

    private static function type(string $type, string $driver): string
    {
        if ($type === 'id') {
            return $driver === 'mysql' ? 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        }
        if ($type === 'int') {
            return $driver === 'mysql' ? 'INT NULL DEFAULT NULL' : 'INTEGER NULL';
        }
        if ($type === 'text') {
            return $driver === 'mysql' ? 'MEDIUMTEXT NULL' : 'TEXT NULL';
        }
        if ($type === 'dt') {
            return $driver === 'mysql' ? 'DATETIME NULL DEFAULT NULL' : 'TEXT NULL';
        }
        $len = (int)substr($type, 4);

        return $driver === 'mysql' ? 'VARCHAR(' . $len . ') NULL DEFAULT NULL' : 'TEXT NULL';
    }
}
