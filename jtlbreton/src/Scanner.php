<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Orchestrates one background step: collect → rules → (hourly) checks → (daily) integrity batch → retention.
 * Guarded by a DB lock with heartbeat: no overlapping runs, stale locks are taken over (resume).
 */
final class Scanner
{
    private const LOCK_STALE = 600;

    public Store $store;
    public Settings $settings;
    public EventStore $events;
    public FindingStore $findings;
    public Integrity $integrity;
    public Advisories $advisories;
    public Inventory $inventory;
    public Http $http;

    public function __construct(public Db $db, public Env $env, string $dataDir, ?Http $http = null)
    {
        $this->store      = new Store($db);
        $this->settings   = new Settings($db);
        $this->events     = new EventStore($this->store);
        $this->findings   = new FindingStore($this->store);
        $this->inventory  = new Inventory($db, $env);
        $this->integrity  = new Integrity($this->store, $env, $this->settings, $this->inventory);
        $this->http       = $http ?? new Http(Advisories::HOSTS);
        $this->advisories = new Advisories($this->store, $this->http, $this->settings, $dataDir);
    }

    public function acquire(string $owner, int $now): bool
    {
        if ($this->db->val('SELECT name FROM ' . Schema::LOCK . ' WHERE name = :n', ['n' => 'scan']) === null) {
            $this->db->insert(Schema::LOCK, ['name' => 'scan', 'owner' => null, 'heartbeat' => null]);
        }

        return $this->db->exec(
            'UPDATE ' . Schema::LOCK . ' SET owner = :o, heartbeat = :h WHERE name = :n
                AND (owner IS NULL OR heartbeat IS NULL OR heartbeat < :stale)',
            ['o' => $owner, 'h' => T::fmt($now), 'n' => 'scan', 'stale' => T::fmt($now - self::LOCK_STALE)]
        ) === 1;
    }

    public function release(string $owner): void
    {
        $this->db->exec('UPDATE ' . Schema::LOCK . ' SET owner = NULL, heartbeat = NULL WHERE name = :n AND owner = :o',
            ['n' => 'scan', 'o' => $owner]);
    }

    /**
     * @param array{force_checks?: bool, force_integrity?: bool, only?: string[]} $opt
     * @return array{ran: bool, pending: bool, created: int[], message: string}
     */
    public function step(int $now, ?float $budget = null, array $opt = []): array
    {
        $owner = bin2hex(random_bytes(8));
        if (!$this->acquire($owner, $now)) {
            return ['ran' => false, 'pending' => true, 'created' => [], 'message' => 'Eine andere Prüfung läuft bereits.'];
        }
        $deadline = microtime(true) + ($budget ?? (float)$this->settings->int('batch_seconds'));
        $created  = [];
        $pending  = false;
        try {
            (new Collectors($this->store, $this->env, $this->settings))->runAll($now);
            $created = (new RuleEngine($this->store, $this->events, $this->settings))->run();
            $this->store->setSnapshot('last_monitor', T::fmt($now), $now);

            $lastChecks = T::ts($this->store->snapshot('last_checks')) ?? 0;
            if (!empty($opt['force_checks']) || $lastChecks < $now - 3600) {
                $this->runChecks($now, $opt['only'] ?? null);
                $this->store->setSnapshot('last_checks', T::fmt($now), $now);
            }

            $run = $this->integrity->currentRun();
            if ($run === null) {
                $last = $this->integrity->lastDone();
                $due  = $last === null || (T::ts((string)$last['finished']) ?? 0) < $now - 86400;
                if (!empty($opt['force_integrity']) || $due) {
                    $this->integrity->start($now);
                    $run = $this->integrity->currentRun();
                }
            }
            if ($run !== null) {
                if ($this->integrity->step($now, $deadline)) {
                    $this->applyIntegrity($now);
                } else {
                    $pending = true;
                }
            }

            $lastRet = T::ts($this->store->snapshot('last_retention')) ?? 0;
            if ($lastRet < $now - 86400) {
                (new Retention($this->store, $this->settings))->run($now);
                $this->store->setSnapshot('last_retention', T::fmt($now), $now);
            }
            if (!$pending) {
                $this->store->setSnapshot('last_success', T::fmt($now), $now);
            }
            (new Notifier($this->store, $this->settings))->notify($created, $now);
        } catch (\Throwable $e) {
            $this->store->setSnapshot('last_error', T::fmt($now) . ' ' . mb_substr($e->getMessage(), 0, 500), $now);
            $this->release($owner);

            return ['ran' => true, 'pending' => true, 'created' => $created, 'message' => 'Fehler: ' . $e->getMessage()];
        }
        $this->release($owner);

        return ['ran' => true, 'pending' => $pending, 'created' => $created, 'message' => $pending ? 'Dateiprüfung läuft weiter im Hintergrund.' : 'Prüfung abgeschlossen.'];
    }

    /**
     * @param string[]|null $only
     */
    public function runChecks(int $now, ?array $only = null): void
    {
        $checks = new Checks($this->store, $this->env, $this->settings, $this->advisories, $this->inventory, $this->http);
        foreach (Checks::ids() as $id) {
            if ($only !== null && !in_array($id, $only, true)) {
                continue;
            }
            $this->findings->saveCheck($checks->run($id, $now), $now);
        }
        $this->store->source('bulletin_php', 'Sicherheitsmeldungen php.net', $this->settings->bool('online_bulletins')
            ? ($this->store->cacheGet('php:' . implode('.', array_slice(explode('.', $this->env->phpVersion), 0, 2))) !== null ? 'ok' : 'kaputt')
            : 'deaktiviert', $now, null, Advisories::PHP_JSON);
    }

    public function applyIntegrity(int $now): void
    {
        $res = $this->integrity->evaluate($now);
        if ($res === null) {
            return;
        }
        $this->findings->saveCheck($res['core'], $now);
        $this->findings->saveCheck($res['ext'], $now);
        $this->store->setSnapshot('integrity_result', json_encode($res, JSON_UNESCAPED_UNICODE) ?: '{}', $now);
    }

    /**
     * Collected warnings that must be shown separately from the score.
     *
     * @return array<int, array{level: string, text: string}>
     */
    public function warnings(int $now): array
    {
        $w     = [];
        $stale = $this->settings->int('stale_hours');
        $last  = T::ts($this->store->snapshot('last_success'));
        if ($last === null) {
            $w[] = ['level' => 'warning', 'text' => 'Noch keine erfolgreiche Prüfung. Bitte „Jetzt prüfen“ ausführen oder Cronjob prüfen.'];
        } elseif ($last < $now - $stale * 3600) {
            $w[] = ['level' => 'danger', 'text' => 'Prüfung veraltet: letzte erfolgreiche Prüfung am ' . date('d.m.Y H:i', $last)
                . '. Läuft der JTL-Cronjob „JTLBreton Sicherheitsprüfung“?'];
        }
        foreach ($this->db->all('SELECT * FROM ' . Schema::SOURCE . ' ORDER BY source') as $s) {
            $isBulletin = str_starts_with((string)$s['source'], 'bulletin_');
            if (in_array($s['status'], ['kaputt', 'deaktiviert'], true)) {
                $w[] = ['level' => $isBulletin ? 'warning' : 'danger', 'text' => ($isBulletin ? 'Sicherheitsmeldungen nicht aktualisierbar: ' : 'Protokollquelle gestört: ')
                    . $s['label'] . ' – ' . ($s['note'] ?: $s['status'])];
            } elseif ($isBulletin && (T::ts((string)$s['last_ok']) ?? 0) < $now - $this->settings->int('bulletin_max_age_h') * 3600) {
                $w[] = ['level' => 'warning', 'text' => 'Sicherheitsmeldungen veraltet: ' . $s['label'] . ', letzter Erfolg ' . T::de((string)$s['last_ok'])];
            }
        }
        $err = $this->store->snapshot('last_error');
        if ($err !== null && (T::ts(substr($err, 0, 19)) ?? 0) > ($last ?? 0)) {
            $w[] = ['level' => 'danger', 'text' => 'Letzter Prüflauf mit Fehler: ' . $err];
        }

        return $w;
    }
}
