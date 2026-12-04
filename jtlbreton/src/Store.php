<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Small persistence helpers: audit log, observations, snapshots, source coverage, cache.
 */
final class Store
{
    public function __construct(private Db $db)
    {
    }

    public function db(): Db
    {
        return $this->db;
    }

    public function audit(int $now, string $actor, string $action, string $target, string $detail = ''): void
    {
        $this->db->insert(Schema::AUDIT, [
            'ts'     => T::fmt($now),
            'actor'  => mb_substr($actor, 0, 128),
            'action' => mb_substr($action, 0, 64),
            'target' => mb_substr($target, 0, 255),
            'detail' => mb_substr($detail, 0, 4000),
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function observe(
        string $kind,
        int $ts,
        string $actor = '',
        string $ip = '',
        string $source = '',
        string $scope = '',
        int $volume = 0,
        array $data = []
    ): int {
        return $this->db->insert(Schema::OBSERVATION, [
            'kind'   => $kind,
            'ts'     => T::fmt($ts),
            'actor'  => mb_substr($actor, 0, 128),
            'ip'     => mb_substr($ip, 0, 64),
            'source' => mb_substr($source, 0, 64),
            'scope'  => mb_substr($scope, 0, 32),
            'volume' => $volume,
            'data'   => $data === [] ? null : json_encode($data, JSON_UNESCAPED_UNICODE),
        ]);
    }

    public function snapshot(string $k): ?string
    {
        $v = $this->db->val('SELECT v FROM ' . Schema::SNAPSHOT . ' WHERE k = :k', ['k' => $k]);

        return $v === null ? null : (string)$v;
    }

    public function setSnapshot(string $k, string $v, int $now): void
    {
        if ($this->db->update(Schema::SNAPSHOT, ['v' => $v, 'updated' => T::fmt($now)], ['k' => $k]) === 0
            && $this->snapshot($k) === null) {
            $this->db->insert(Schema::SNAPSHOT, ['k' => $k, 'v' => $v, 'updated' => T::fmt($now)]);
        }
    }

    /**
     * status: ok | kaputt | deaktiviert | keine_daten | nicht_sichtbar
     */
    public function source(
        string $source,
        string $label,
        string $status,
        int $now,
        ?string $coverageFrom = null,
        string $note = ''
    ): void {
        $row = $this->db->one('SELECT * FROM ' . Schema::SOURCE . ' WHERE source = :s', ['s' => $source]);
        $upd = [
            'label'        => $label,
            'status'       => $status,
            'last_attempt' => T::fmt($now),
            'note'         => $note,
        ];
        if ($status === 'ok') {
            $upd['last_ok']     = T::fmt($now);
            $upd['coverage_to'] = T::fmt($now);
        }
        if ($coverageFrom !== null) {
            $upd['coverage_from'] = $coverageFrom;
        }
        if ($row === null) {
            $upd['source'] = $source;
            $this->db->insert(Schema::SOURCE, $upd);
        } else {
            $this->db->update(Schema::SOURCE, $upd, ['source' => $source]);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function cacheGet(string $k): ?array
    {
        return $this->db->one('SELECT * FROM ' . Schema::CACHE . ' WHERE k = :k', ['k' => $k]);
    }

    public function cacheSet(string $k, string $v, bool $ok, int $now): void
    {
        $this->db->exec('DELETE FROM ' . Schema::CACHE . ' WHERE k = :k', ['k' => $k]);
        $this->db->insert(Schema::CACHE, ['k' => $k, 'v' => $v, 'fetched_at' => T::fmt($now), 'ok' => $ok ? 1 : 0]);
    }

    public static function maskIp(string $ip, string $mode): string
    {
        if ($mode !== 'gekuerzt' || $ip === '') {
            return $ip;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return preg_replace('/\.\d+$/', '.0', $ip) ?? $ip;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $bin = inet_pton($ip);
            if ($bin !== false) {
                return (string)inet_ntop(substr($bin, 0, 6) . str_repeat("\0", 10));
            }
        }

        return $ip;
    }
}
