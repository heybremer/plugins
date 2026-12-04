<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Read-only collectors over JTL core tables. Each collector writes normalized observations
 * and the coverage state of its source. References (local core 5.6.1):
 *  - tjtllog / BackendAuthLogger: includes/src/Services/Factory.php, ProcessingHandler/NiceDBHandler.php
 *  - tadminlogin, tadminrechtegruppe, active_admin_sessions, api_keys, tsynclogin: install++/initial_schema.sql
 *  - cAbgeholt='Y' set on Wawi acknowledgement: includes/src/dbeS/Sync/Orders.php, dbeS/Sync/Customer.php
 */
final class Collectors
{
    public const SOURCES = [
        'auth_log'  => 'Admin-Login-Protokoll (JTL BackendAuthLogger)',
        'accounts'  => 'Admin-Konten und Rechte (tadminlogin, tadminrechtegruppe)',
        'sessions'  => 'Admin-Sitzungen (active_admin_sessions)',
        'transfers' => 'Wawi-Abrufe (cAbgeholt in tbestellung, tkunde)',
        'api'       => 'REST-API-Schlüssel und Sync-Zugang (api_keys, tsynclogin)',
        'exports'   => 'Exportformate (HOOK_EXPORT_START)',
    ];

    /** Events JTL cannot see at all, with the source an investigator needs instead. */
    public const INVISIBLE = [
        'Direkte Datenbankzugriffe (phpMyAdmin, SQL-Clients)' => 'MySQL-Audit-Log / Hosting-Datenbankprotokoll',
        'Datei-Downloads per FTP/SFTP/SSH'                     => 'FTP-/SSH-Protokolle des Hosters',
        'Einzelne REST-API-Abrufe (Kunden, Bestellungen)'      => 'Webserver-Access-Log (Pfad /api/…)',
        'Seitenaufrufe im Backend und Kundenkonto'             => 'Webserver-Access-Log',
        'Datenzugriffe durch Plugins von Drittanbietern'       => 'Plugin-eigene Protokolle / Access-Log',
    ];

    public function __construct(private Store $store, private Env $env, private Settings $settings)
    {
    }

    public function runAll(int $now): void
    {
        foreach (['authLog', 'accounts', 'sessions', 'transfers', 'api'] as $m) {
            try {
                $this->$m($now);
            } catch (\Throwable $e) {
                $src = ['authLog' => 'auth_log'][$m] ?? $m;
                $this->store->source($src, self::SOURCES[$src], 'kaputt', $now, null, 'Fehler: ' . $e->getMessage());
            }
        }
        $this->exportsCoverage($now);
    }

    public function authLog(int $now): void
    {
        $db     = $this->store->db();
        $modes  = $this->env->loggerModes;
        $ipMode = $this->settings->str('ip_mode');
        if (!in_array('db', $modes, true) && !in_array('file', $modes, true)) {
            $this->store->source(
                'auth_log',
                self::SOURCES['auth_log'],
                'deaktiviert',
                $now,
                null,
                'Die JTL-Einstellung „Adminloginversuche loggen?“ (admin_login_logger_mode) steht weder auf „in Datenbank“ '
                . 'noch auf „in Textdatei“ (aktueller Wert: ' . ($modes === [] ? 'leer' : implode(', ', $modes)) . '). '
                . 'JTL schreibt dadurch keine Login-Protokolle; fehlgeschlagene Admin-Logins sind nicht sichtbar.'
            );

            return;
        }
        $count = 0;
        if (in_array('db', $modes, true)) {
            if (!$db->tableExists('tjtllog')) {
                $this->store->source('auth_log', self::SOURCES['auth_log'], 'kaputt', $now, null, 'Tabelle tjtllog fehlt.');

                return;
            }
            $cursor = (int)($this->store->snapshot('cursor_auth_db') ?? 0);
            $rows   = $db->all(
                "SELECT kLog, cLog, dErstellt FROM tjtllog WHERE cKey = 'auth' AND kLog > :c ORDER BY kLog LIMIT 2000",
                ['c' => $cursor]
            );
            foreach ($rows as $r) {
                $cursor = max($cursor, (int)$r['kLog']);
                $p      = AuthLogParser::parse((string)$r['cLog']);
                if ($p === null) {
                    continue;
                }
                $this->store->observe(
                    $p['result'] === 'ok' ? 'login_ok' : 'login_failed',
                    T::ts((string)$r['dErstellt']) ?? $now,
                    $p['user'],
                    Store::maskIp($p['ip'], $ipMode),
                    'auth_log',
                    '',
                    0,
                    $p['reason'] !== '' ? ['reason' => $p['reason']] : []
                );
                ++$count;
            }
            $this->store->setSnapshot('cursor_auth_db', (string)$cursor, $now);
            $from = $db->val("SELECT MIN(dErstellt) FROM tjtllog WHERE cKey = 'auth'");
            $this->store->source(
                'auth_log',
                self::SOURCES['auth_log'],
                $from === null ? 'keine_daten' : 'ok',
                $now,
                $from === null ? null : (string)$from,
                $from === null ? 'Protokollierung aktiv, aber noch keine Einträge vorhanden.' : 'Quelle: tjtllog (Datenbank).'
            );
        }
        if (in_array('file', $modes, true)) {
            $this->authFile($now, $ipMode);
        }
    }

    private function authFile(int $now, string $ipMode): void
    {
        $file = $this->env->authLogFile;
        if (!is_file($file) || !is_readable($file)) {
            $this->store->source(
                'auth_log_file',
                'Admin-Login-Protokoll (Datei auth.log)',
                'keine_daten',
                $now,
                null,
                'Datei ' . basename($file) . ' nicht vorhanden oder nicht lesbar.'
            );

            return;
        }
        $size   = (int)filesize($file);
        $offset = (int)($this->store->snapshot('cursor_auth_file') ?? 0);
        if ($offset > $size) {
            $offset = 0;
        }
        $fh = fopen($file, 'rb');
        if ($fh === false) {
            return;
        }
        fseek($fh, $offset);
        $read  = 0;
        $first = $this->store->snapshot('auth_file_first');
        while (!feof($fh) && $read < 2_000_000) {
            $line = fgets($fh);
            if ($line === false) {
                break;
            }
            if (!str_ends_with($line, "\n")) {
                break;
            }
            $read   += strlen($line);
            $offset += strlen($line);
            $p       = AuthLogParser::parseFileLine($line);
            if ($p === null) {
                continue;
            }
            if ($first === null) {
                $first = T::fmt($p['ts']);
                $this->store->setSnapshot('auth_file_first', $first, $now);
            }
            $this->store->observe(
                $p['result'] === 'ok' ? 'login_ok' : 'login_failed',
                $p['ts'],
                $p['user'],
                Store::maskIp($p['ip'], $ipMode),
                'auth_log',
                '',
                0,
                $p['reason'] !== '' ? ['reason' => $p['reason']] : []
            );
        }
        fclose($fh);
        $this->store->setSnapshot('cursor_auth_file', (string)$offset, $now);
        $this->store->source(
            'auth_log_file',
            'Admin-Login-Protokoll (Datei auth.log)',
            $first === null ? 'keine_daten' : 'ok',
            $now,
            $first,
            'Quelle: jtllogs/auth.log.'
        );
    }

    public function accounts(int $now): void
    {
        $db = $this->store->db();
        if (!$db->tableExists('tadminlogin')) {
            $this->store->source('accounts', self::SOURCES['accounts'], 'kaputt', $now, null, 'Tabelle tadminlogin fehlt.');

            return;
        }
        $accounts = [];
        foreach ($db->all(
            'SELECT kAdminlogin, cLogin, kAdminlogingruppe, bAktiv, b2FAauth, locked_at, dGueltigBis FROM tadminlogin'
        ) as $r) {
            $accounts[(string)$r['kAdminlogin']] = [
                'login'  => (string)$r['cLogin'],
                'group'  => (int)$r['kAdminlogingruppe'],
                'active' => (int)$r['bAktiv'],
                'twofa'  => (int)$r['b2FAauth'],
                'locked' => $r['locked_at'] !== null && !str_starts_with((string)$r['locked_at'], '0000') ? 1 : 0,
            ];
        }
        $perms = [];
        if ($db->tableExists('tadminrechtegruppe')) {
            foreach ($db->all('SELECT kAdminlogingruppe, cRecht FROM tadminrechtegruppe') as $r) {
                $perms[(string)$r['kAdminlogingruppe']][] = (string)$r['cRecht'];
            }
        }
        foreach ($perms as &$list) {
            sort($list);
        }
        unset($list);

        $prevA = $this->store->snapshot('accounts');
        $prevP = $this->store->snapshot('group_perms');
        $this->store->setSnapshot('accounts', json_encode($accounts) ?: '{}', $now);
        $this->store->setSnapshot('group_perms', json_encode($perms) ?: '{}', $now);
        if ($prevA === null) {
            $this->store->setSnapshot('accounts_since', T::fmt($now), $now);
            $this->store->audit($now, 'system', 'baseline', 'Admin-Konten', count($accounts) . ' Konten als Ausgangsstand erfasst');
            $this->store->source(
                'accounts',
                self::SOURCES['accounts'],
                'ok',
                $now,
                T::fmt($now),
                'Ausgangsstand erfasst. Änderungen vor diesem Zeitpunkt sind nicht bekannt (tadminlogin hat kein Anlagedatum).'
            );

            return;
        }
        $old    = json_decode($prevA, true) ?: [];
        $oldP   = json_decode((string)$prevP, true) ?: [];
        $ag     = $this->env->adminGroup;
        foreach ($accounts as $id => $a) {
            $actor = $this->hookActor($a['login'], $now);
            if (!isset($old[$id])) {
                $this->store->observe('account_created', $now, $a['login'], '', 'accounts', '', 0, [
                    'group' => $a['group'], 'admin_group' => $a['group'] === $ag, 'by' => $actor,
                ]);
                continue;
            }
            $o = $old[$id];
            if ((int)$o['group'] !== $a['group']) {
                $this->store->observe('account_group_changed', $now, $a['login'], '', 'accounts', '', 0, [
                    'from' => (int)$o['group'], 'to' => $a['group'], 'to_admin_group' => $a['group'] === $ag, 'by' => $actor,
                ]);
            }
            if ((int)$o['active'] === 0 && $a['active'] === 1) {
                $this->store->observe('account_reactivated', $now, $a['login'], '', 'accounts', '', 0, ['by' => $actor]);
            }
            if ((int)$o['twofa'] === 1 && $a['twofa'] === 0) {
                $this->store->observe('account_2fa_disabled', $now, $a['login'], '', 'accounts', '', 0, ['by' => $actor]);
            }
            if ((string)$o['login'] !== $a['login']) {
                $this->store->observe('account_renamed', $now, $a['login'], '', 'accounts', '', 0, [
                    'from' => (string)$o['login'], 'by' => $actor,
                ]);
            }
        }
        foreach ($old as $id => $o) {
            if (!isset($accounts[$id])) {
                $this->store->observe('account_deleted', $now, (string)$o['login'], '', 'accounts', '', 0, [
                    'by' => $this->hookActor((string)$o['login'], $now),
                ]);
            }
        }
        foreach ($perms + $oldP as $gid => $_) {
            $new = $perms[$gid] ?? [];
            $was = $oldP[$gid] ?? [];
            if ($new === $was) {
                continue;
            }
            $members = [];
            foreach ($accounts as $a) {
                if ((string)$a['group'] === (string)$gid) {
                    $members[] = $a['login'];
                }
            }
            $this->store->observe('group_permissions_changed', $now, 'gruppe:' . $gid, '', 'accounts', '', 0, [
                'group'   => (int)$gid,
                'added'   => array_values(array_diff($new, $was)),
                'removed' => array_values(array_diff($was, $new)),
                'members' => $members,
            ]);
        }
        $this->store->source(
            'accounts',
            self::SOURCES['accounts'],
            'ok',
            $now,
            $this->store->snapshot('accounts_since'),
            'Vergleich mit dem letzten Stand.'
        );
    }

    public function sessions(int $now): void
    {
        $db = $this->store->db();
        if (!$db->tableExists('active_admin_sessions')) {
            $this->store->source(
                'sessions',
                self::SOURCES['sessions'],
                'nicht_sichtbar',
                $now,
                null,
                'Tabelle active_admin_sessions gibt es in dieser JTL-Version nicht.'
            );

            return;
        }
        $cursor = $this->store->snapshot('cursor_sessions');
        if ($cursor === null) {
            $max = (int)($db->val('SELECT MAX(id) FROM active_admin_sessions') ?? 0);
            $this->store->setSnapshot('cursor_sessions', (string)$max, $now);
            $this->store->setSnapshot('sessions_since', T::fmt($now), $now);
            $this->store->source('sessions', self::SOURCES['sessions'], 'ok', $now, T::fmt($now), 'Ausgangsstand erfasst.');

            return;
        }
        $c = (int)$cursor;
        foreach ($db->all(
            'SELECT a.id, a.userID, a.updated, l.cLogin FROM active_admin_sessions a
                LEFT JOIN tadminlogin l ON l.kAdminlogin = a.userID
                WHERE a.id > :c ORDER BY a.id LIMIT 500',
            ['c' => $c]
        ) as $r) {
            $c = max($c, (int)$r['id']);
            $this->store->observe(
                'session_new',
                T::ts((string)$r['updated']) ?? $now,
                (string)($r['cLogin'] ?? ('#' . $r['userID'])),
                '',
                'sessions'
            );
        }
        $this->store->setSnapshot('cursor_sessions', (string)$c, $now);
        $this->store->source('sessions', self::SOURCES['sessions'], 'ok', $now, $this->store->snapshot('sessions_since'));
    }

    public function transfers(int $now): void
    {
        $db     = $this->store->db();
        $counts = [];
        foreach (['orders' => 'tbestellung', 'customers' => 'tkunde'] as $scope => $table) {
            if (!$db->columnExists($table, 'cAbgeholt')) {
                continue;
            }
            $counts[$scope] = (int)$db->val('SELECT COUNT(*) FROM ' . $table . " WHERE cAbgeholt = 'Y'");
        }
        if ($counts === []) {
            $this->store->source('transfers', self::SOURCES['transfers'], 'kaputt', $now, null, 'Spalte cAbgeholt nicht gefunden.');

            return;
        }
        $prev   = $this->store->snapshot('transfer_counts');
        $prevTs = T::ts($this->store->snapshot('transfer_ts')) ?? $now;
        $this->store->setSnapshot('transfer_counts', json_encode($counts) ?: '{}', $now);
        $this->store->setSnapshot('transfer_ts', T::fmt($now), $now);
        if ($prev === null) {
            $this->store->setSnapshot('transfers_since', T::fmt($now), $now);
            $this->store->source('transfers', self::SOURCES['transfers'], 'ok', $now, T::fmt($now), 'Ausgangsstand erfasst.');

            return;
        }
        $old       = json_decode($prev, true) ?: [];
        $heartbeat = T::ts($this->store->snapshot('wawi_heartbeat'));
        $wawiSeen  = $heartbeat !== null && $heartbeat >= $prevTs - 300 && $heartbeat <= $now + 60;
        foreach ($counts as $scope => $n) {
            $delta = $n - (int)($old[$scope] ?? $n);
            if ($delta <= 0) {
                continue;
            }
            $this->store->observe(
                'transfer',
                $now,
                $wawiSeen ? 'Wawi-Sync' : '',
                '',
                $wawiSeen ? 'wawi_dbes' : 'unbekannt',
                $scope,
                $delta,
                ['from' => T::fmt($prevTs), 'to' => T::fmt($now), 'wawi_heartbeat' => $heartbeat ? T::fmt($heartbeat) : null]
            );
        }
        $this->store->source(
            'transfers',
            self::SOURCES['transfers'],
            'ok',
            $now,
            $this->store->snapshot('transfers_since'),
            'Abgerufene Datensätze werden je Prüflauf gezählt (Zeitauflösung = Abstand der Prüfläufe).'
        );
    }

    public function api(int $now): void
    {
        $db   = $this->store->db();
        $keys = [];
        if ($db->tableExists('api_keys')) {
            foreach ($db->all('SELECT id FROM api_keys') as $r) {
                $keys[] = (int)$r['id'];
            }
        }
        $sync = '';
        if ($db->tableExists('tsynclogin')) {
            $names = array_map(static fn(array $r): string => (string)$r['cName'], $db->all('SELECT cName FROM tsynclogin'));
            sort($names);
            $sync = hash('sha256', implode("\n", $names));
        }
        $prevKeys = $this->store->snapshot('api_keys');
        $prevSync = $this->store->snapshot('sync_login');
        $this->store->setSnapshot('api_keys', json_encode($keys) ?: '[]', $now);
        $this->store->setSnapshot('sync_login', $sync, $now);
        if ($prevKeys === null) {
            $this->store->setSnapshot('api_since', T::fmt($now), $now);
            $this->store->source('api', self::SOURCES['api'], 'ok', $now, T::fmt($now), 'Ausgangsstand erfasst.');

            return;
        }
        $added = array_values(array_diff($keys, json_decode($prevKeys, true) ?: []));
        if ($added !== []) {
            $this->store->observe('api_key_added', $now, '', '', 'api', '', count($added), ['ids' => $added]);
        }
        if ($prevSync !== null && $prevSync !== $sync) {
            $this->store->observe('sync_login_changed', $now, 'Wawi-Sync', '', 'api');
        }
        $this->store->source(
            'api',
            self::SOURCES['api'],
            'ok',
            $now,
            $this->store->snapshot('api_since'),
            'Einzelne API-Abrufe protokolliert JTL nicht – dafür ist das Webserver-Access-Log nötig.'
        );
    }

    private function exportsCoverage(int $now): void
    {
        $since = $this->store->snapshot('exports_since');
        if ($since === null) {
            $since = T::fmt($now);
            $this->store->setSnapshot('exports_since', $since, $now);
        }
        $this->store->source('exports', self::SOURCES['exports'], 'ok', $now, $since, 'Erfasst ab Plugin-Aktivierung.');
    }

    /**
     * Actor of the latest HOOK_BACKEND_ACCOUNT_EDIT observation for this login (if recorded).
     */
    private function hookActor(string $login, int $now): string
    {
        $r = $this->store->db()->one(
            'SELECT data FROM ' . Schema::OBSERVATION . " WHERE kind = 'account_edit_hook' AND scope = 'konto'
                AND actor <> '' AND ts >= :since AND data LIKE :t ORDER BY id DESC LIMIT 1",
            ['since' => T::fmt($now - 86400), 't' => '%' . json_encode($login, JSON_UNESCAPED_UNICODE) . '%']
        );
        if ($r === null) {
            return '';
        }
        $d = json_decode((string)$r['data'], true);

        return is_array($d) ? (string)($d['by'] ?? '') : '';
    }
}
