<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Security bulletins from fixed trusted sources only:
 *  - OSV.dev (aggregates GitHub Advisory DB + FriendsOfPHP) for Packagist packages
 *  - php.net release JSON for the installed PHP branch
 *  - data/advisories.json: manually curated entries with source URL (JTL-Shop core, plugins)
 * Nothing about the shop is sent except package names + versions (OSV) and the PHP branch (php.net).
 */
final class Advisories
{
    public const OSV_BATCH = 'https://api.osv.dev/v1/querybatch';
    public const OSV_VULN  = 'https://api.osv.dev/v1/vulns/';
    public const PHP_JSON  = 'https://www.php.net/releases/index.php?json&version=';
    public const HOSTS     = ['api.osv.dev', 'www.php.net'];

    private const TTL = 86400;

    public function __construct(
        private Store $store,
        private Http $http,
        private Settings $settings,
        private string $dataDir
    ) {
    }

    public static function normVersion(string $v): string
    {
        $v = ltrim(trim($v), 'vV');

        return preg_replace('/[^0-9A-Za-z.\-+]/', '', $v) ?? $v;
    }

    /**
     * @return array{version: string, date: string, security: bool, supported: string[], fetched: string}|null
     */
    public function phpLatest(string $branch, int $now): ?array
    {
        $key  = 'php:' . $branch;
        $data = $this->cached($key, $now, function () use ($branch): ?string {
            $r = $this->http->request('GET', self::PHP_JSON . rawurlencode($branch));
            if ($r === null || $r['status'] !== 200) {
                return null;
            }
            $j = json_decode($r['body'], true);

            return is_array($j) && isset($j['version']) ? $r['body'] : null;
        });
        if ($data === null) {
            return null;
        }
        $j = json_decode($data['v'], true);

        return [
            'version'   => (string)$j['version'],
            'date'      => (string)($j['date'] ?? ''),
            'security'  => in_array('security', (array)($j['tags'] ?? []), true),
            'supported' => array_map('strval', (array)($j['supported_versions'] ?? [])),
            'fetched'   => (string)$data['fetched_at'],
        ];
    }

    /**
     * @return array{source: string, retrieved: string, branches: array<string, string>}
     */
    public function phpEol(): array
    {
        $j = json_decode((string)@file_get_contents($this->dataDir . 'php_eol.json'), true);

        return is_array($j) ? $j : ['source' => '', 'retrieved' => '', 'branches' => []];
    }

    /**
     * @param array<string, string> $packages name => version
     * @return array<string, array<int, array<string, mixed>>>|null  name => vulns; null if source unavailable
     */
    public function osv(array $packages, int $now): ?array
    {
        $out     = [];
        $missing = [];
        foreach ($packages as $name => $ver) {
            $c = $this->store->cacheGet('osv:' . $name . '@' . $ver);
            if ($c !== null && (int)$c['ok'] === 1 && (T::ts((string)$c['fetched_at']) ?? 0) > $now - self::TTL) {
                $out[$name] = json_decode((string)$c['v'], true) ?: [];
            } else {
                $missing[$name] = $ver;
            }
        }
        if ($missing === []) {
            return $out;
        }
        if (!$this->settings->bool('online_bulletins')) {
            return $out === [] ? null : $out;
        }
        $names   = array_keys($missing);
        $queries = array_map(
            static fn(string $n): array => ['package' => ['ecosystem' => 'Packagist', 'name' => $n], 'version' => $missing[$n]],
            $names
        );
        $failed = false;
        foreach (array_chunk($queries, 200, true) as $chunk) {
            $r = $this->http->request('POST', self::OSV_BATCH, json_encode(['queries' => array_values($chunk)]) ?: '');
            $j = $r !== null && $r['status'] === 200 ? json_decode($r['body'], true) : null;
            if (!is_array($j) || !isset($j['results'])) {
                $failed = true;
                break;
            }
            foreach (array_values($chunk) as $i => $q) {
                $name  = $q['package']['name'];
                $ids   = array_column((array)($j['results'][$i]['vulns'] ?? []), 'id');
                $vulns = [];
                foreach (array_slice($ids, 0, 15) as $id) {
                    $v = $this->osvDetail((string)$id, $name, $missing[$name], $now);
                    if ($v !== null) {
                        $vulns[] = $v;
                    }
                }
                $out[$name] = $vulns;
                $this->store->cacheSet('osv:' . $name . '@' . $missing[$name], json_encode($vulns) ?: '[]', true, $now);
            }
        }
        if ($failed) {
            $this->store->source('bulletin_osv', 'Sicherheitsmeldungen OSV.dev (Packagist)', 'kaputt', $now, null, 'OSV.dev nicht erreichbar.');

            return $out === [] ? null : $out;
        }
        $this->store->source('bulletin_osv', 'Sicherheitsmeldungen OSV.dev (Packagist)', 'ok', $now, null, self::OSV_BATCH);

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function osvDetail(string $id, string $pkg, string $current, int $now): ?array
    {
        $data = $this->cached('osvv:' . $id, $now, function () use ($id): ?string {
            $r = $this->http->request('GET', self::OSV_VULN . rawurlencode($id));

            return $r !== null && $r['status'] === 200 ? $r['body'] : null;
        });
        if ($data === null) {
            return ['id' => $id, 'summary' => '', 'affected' => 'Unbekannt', 'fixed' => null, 'url' => 'https://osv.dev/vulnerability/' . $id,
                'published' => '', 'severity' => '', 'aliases' => []];
        }
        $j = json_decode((string)$data['v'], true) ?: [];
        [$ranges, $fixed] = self::rangesFor($j, $pkg, $current);

        return [
            'id'        => $id,
            'summary'   => mb_substr((string)($j['summary'] ?? ''), 0, 300),
            'aliases'   => array_slice((array)($j['aliases'] ?? []), 0, 5),
            'severity'  => (string)($j['database_specific']['severity'] ?? ''),
            'affected'  => $ranges,
            'fixed'     => $fixed,
            'published' => substr((string)($j['published'] ?? ''), 0, 10),
            'url'       => 'https://osv.dev/vulnerability/' . $id,
        ];
    }

    /**
     * @param array<string, mixed> $vuln OSV record
     * @return array{0: string, 1: ?string} human readable affected range, lowest fixed version above current
     */
    public static function rangesFor(array $vuln, string $pkg, string $current): array
    {
        $parts = [];
        $fixed = null;
        foreach ((array)($vuln['affected'] ?? []) as $aff) {
            if (strcasecmp((string)($aff['package']['name'] ?? ''), $pkg) !== 0) {
                continue;
            }
            foreach ((array)($aff['ranges'] ?? []) as $range) {
                $intro = null;
                foreach ((array)($range['events'] ?? []) as $ev) {
                    if (isset($ev['introduced'])) {
                        $intro = (string)$ev['introduced'];
                    } elseif (isset($ev['fixed'])) {
                        $f       = (string)$ev['fixed'];
                        $parts[] = ($intro !== null && $intro !== '0' ? '>= ' . $intro . ', ' : '') . '< ' . $f;
                        if (version_compare(self::normVersion($current), self::normVersion($f), '<')
                            && ($fixed === null || version_compare($f, $fixed, '<'))) {
                            $fixed = $f;
                        }
                        $intro = null;
                    }
                }
                if ($intro !== null) {
                    $parts[] = '>= ' . $intro . ' (kein Fix)';
                }
            }
        }

        return [$parts === [] ? 'Unbekannt' : implode(' | ', array_unique($parts)), $fixed];
    }

    /**
     * Curated local advisories (JTL-Shop core, plugins). Each entry must carry source + url + published.
     *
     * @return array<int, array<string, mixed>>
     */
    public function local(): array
    {
        $j = json_decode((string)@file_get_contents($this->dataDir . 'advisories.json'), true);
        $e = is_array($j) ? (array)($j['entries'] ?? []) : [];

        return array_values(array_filter(
            $e,
            static fn($a): bool => is_array($a) && !empty($a['component']) && !empty($a['url']) && !empty($a['source'])
        ));
    }

    public function localMeta(): array
    {
        $j = json_decode((string)@file_get_contents($this->dataDir . 'advisories.json'), true);

        return ['updated' => (string)($j['updated'] ?? ''), 'note' => (string)($j['note'] ?? '')];
    }

    /**
     * Matches curated advisories for a component/version.
     *
     * @return array<int, array<string, mixed>>
     */
    public function matchLocal(string $component, string $version): array
    {
        $hits = [];
        foreach ($this->local() as $a) {
            if (strcasecmp((string)$a['component'], $component) !== 0) {
                continue;
            }
            foreach ((array)($a['affected'] ?? []) as $r) {
                $intro = (string)($r['introduced'] ?? '0');
                $fix   = isset($r['fixed']) ? (string)$r['fixed'] : null;
                $v     = self::normVersion($version);
                if (version_compare($v, self::normVersion($intro), '>=')
                    && ($fix === null || version_compare($v, self::normVersion($fix), '<'))) {
                    $hits[] = $a + ['fixed' => $fix, 'range' => '>= ' . $intro . ($fix ? ', < ' . $fix : '')];
                    break;
                }
            }
        }

        return $hits;
    }

    /**
     * @param callable(): ?string $fetch
     * @return array<string, mixed>|null
     */
    private function cached(string $key, int $now, callable $fetch): ?array
    {
        $c     = $this->store->cacheGet($key);
        $fresh = $c !== null && (int)$c['ok'] === 1 && (T::ts((string)$c['fetched_at']) ?? 0) > $now - self::TTL;
        if ($fresh) {
            return $c;
        }
        if ($this->settings->bool('online_bulletins')) {
            $v = $fetch();
            if ($v !== null) {
                $this->store->cacheSet($key, $v, true, $now);

                return ['v' => $v, 'fetched_at' => T::fmt($now), 'ok' => 1];
            }
        }

        return $c !== null && (int)$c['ok'] === 1 ? $c : null;
    }
}
