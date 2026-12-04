<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Turns new observations into suspicions. Processes each observation exactly once (cursor),
 * windows are evaluated against stored history.
 */
final class RuleEngine
{
    public const RULES = [
        'R01' => 'Wiederholte fehlgeschlagene Admin-Logins (Benutzer)',
        'R02' => 'Wiederholte fehlgeschlagene Admin-Logins (IP-Adresse)',
        'R03' => 'Erfolgreicher Login nach Fehlversuchen',
        'R04' => 'Admin-Anmeldung außerhalb der Arbeitszeit',
        'R05' => 'Neues Admin-Konto',
        'R06' => 'Rechteänderung an Konto oder Gruppe',
        'R07' => 'Kontoänderung (Reaktivierung, 2FA aus, Umbenennung, Löschung)',
        'R08' => 'Neuer REST-API-Schlüssel / geänderter Sync-Zugang',
        'R09' => 'Erwarteter Job: Volumen überschritten',
        'R10' => 'Erwarteter Job: außerhalb des Zeitfensters',
        'R11' => 'Datenübertragung ohne definierten Job',
        'R12' => 'Datenabruf aus unbekannter Quelle',
        'R13' => 'Neu berechtigtes Konto mit Massenexport / Massenabruf',
    ];

    private const STEP_LOGIN = 'Prüfen Sie im Webserver-Access-Log alle Anfragen dieser IP-Adresse auf /admin. '
        . 'Fragen Sie den Kontoinhaber, ob die Anmeldung von ihm stammt. Bei Zweifel: Passwort ändern und 2FA aktivieren '
        . '(manuell im JTL-Backend – das Plugin sperrt keine Konten).';
    private const STEP_ACCOUNT = 'Klären Sie, wer die Änderung beauftragt hat (Backend → Benutzerverwaltung). '
        . 'Stimmt sie nicht mit einem Ticket/Auftrag überein: Konto im Backend deaktivieren und Zugangsdaten aller Admins prüfen.';
    private const STEP_TRANSFER = 'Vergleichen Sie Zeitpunkt und Menge mit dem JTL-Wawi-Abgleichprotokoll und dem '
        . 'Webserver-Access-Log (Pfad /dbeS/). Prüfen Sie, ob die Sync-Zugangsdaten nur in der Wawi hinterlegt sind.';

    /** @var int[] */
    private array $created = [];

    public function __construct(private Store $store, private EventStore $events, private Settings $settings)
    {
    }

    /**
     * @return int[] ids of newly created events
     */
    public function run(int $limit = 2000): array
    {
        $this->created = [];
        $db            = $this->store->db();
        $cursor        = (int)($this->store->snapshot('cursor_rules') ?? 0);
        $now           = time();
        $rows          = $db->all(
            'SELECT * FROM ' . Schema::OBSERVATION . ' WHERE id > :c ORDER BY id LIMIT ' . max(1, $limit),
            ['c' => $cursor]
        );
        foreach ($rows as $o) {
            $cursor = (int)$o['id'];
            $o['t'] = T::ts((string)$o['ts']) ?? $now;
            $o['d'] = json_decode((string)($o['data'] ?? ''), true) ?: [];
            match ((string)$o['kind']) {
                'login_failed'              => $this->loginFailed($o),
                'login_ok'                  => $this->loginOk($o),
                'session_new'               => $this->offHours($o),
                'account_created'           => $this->accountCreated($o),
                'account_group_changed',
                'group_permissions_changed' => $this->privilege($o),
                'account_reactivated',
                'account_2fa_disabled',
                'account_renamed',
                'account_deleted'           => $this->accountModified($o),
                'api_key_added',
                'sync_login_changed'        => $this->access($o),
                'transfer', 'export'        => $this->transfer($o),
                default                     => null,
            };
        }
        $this->store->setSnapshot('cursor_rules', (string)$cursor, $now);

        return $this->created;
    }

    /**
     * @param array<string, mixed> $e
     */
    private function raise(array $e): void
    {
        $r = $this->events->raise($e);
        if ($r['created']) {
            $this->created[] = $r['id'];
        }
    }

    /**
     * @param array<string, mixed> $o
     */
    private function loginFailed(array $o): void
    {
        $db   = $this->store->db();
        $win  = $this->settings->int('brute_window_min');
        $thr  = $this->settings->int('brute_threshold');
        $from = T::fmt($o['t'] - $win * 60);
        $n    = (int)$db->val(
            'SELECT COUNT(*) FROM ' . Schema::OBSERVATION . " WHERE kind = 'login_failed' AND actor = :a
                AND ts >= :f AND ts <= :t AND id <= :id",
            ['a' => $o['actor'], 'f' => $from, 't' => $o['ts'], 'id' => $o['id']]
        );
        if ($n >= $thr) {
            $this->raise([
                'rule'          => 'R01',
                'key'           => 'R01:' . $o['actor'],
                'severity'      => 'hoch',
                'title'         => $n . ' fehlgeschlagene Admin-Logins für „' . $o['actor'] . '“',
                'source'        => 'auth_log',
                'source_known'  => true,
                'count'         => $n,
                'investigation' => self::STEP_LOGIN,
                'label'         => $n . ' Fehlversuche in ' . $win . ' Min. (zuletzt von ' . ($o['ip'] ?: '?') . ', Grund: '
                    . ($o['d']['reason'] ?? '?') . ')',
                'obs_id'        => (int)$o['id'],
                'ts'            => $o['t'],
                'details'       => ['Benutzer' => $o['actor'], 'IP' => $o['ip'], 'Fenster (Min.)' => $win],
            ]);
        }
        if ((string)$o['ip'] === '') {
            return;
        }
        $rows = $db->all(
            'SELECT actor FROM ' . Schema::OBSERVATION . " WHERE kind = 'login_failed' AND ip = :ip
                AND ts >= :f AND ts <= :t AND id <= :id",
            ['ip' => $o['ip'], 'f' => $from, 't' => $o['ts'], 'id' => $o['id']]
        );
        $users = array_unique(array_column($rows, 'actor'));
        if (count($rows) >= $thr && count($users) > 1) {
            $this->raise([
                'rule'          => 'R02',
                'key'           => 'R02:' . $o['ip'],
                'severity'      => 'hoch',
                'title'         => count($rows) . ' fehlgeschlagene Admin-Logins von IP ' . $o['ip'],
                'source'        => 'auth_log',
                'source_known'  => true,
                'count'         => count($rows),
                'investigation' => self::STEP_LOGIN,
                'label'         => count($rows) . ' Fehlversuche für ' . count($users) . ' Benutzernamen in ' . $win . ' Min.',
                'obs_id'        => (int)$o['id'],
                'ts'            => $o['t'],
                'details'       => ['IP' => $o['ip'], 'Benutzernamen' => implode(', ', array_slice($users, 0, 10))],
            ]);
        }
    }

    /**
     * @param array<string, mixed> $o
     */
    private function loginOk(array $o): void
    {
        $win = $this->settings->int('fts_window_min');
        $thr = $this->settings->int('fts_threshold');
        $rows = $this->store->db()->all(
            'SELECT ts, ip FROM ' . Schema::OBSERVATION . " WHERE kind = 'login_failed' AND actor = :a
                AND ts >= :f AND ts <= :t AND id < :id ORDER BY id",
            ['a' => $o['actor'], 'f' => T::fmt($o['t'] - $win * 60), 't' => $o['ts'], 'id' => $o['id']]
        );
        if (count($rows) >= $thr) {
            $ips = array_values(array_unique(array_filter(array_column($rows, 'ip'))));
            $this->raise([
                'rule'          => 'R03',
                'key'           => 'R03:' . $o['actor'],
                'severity'      => 'kritisch',
                'title'         => 'Erfolgreicher Admin-Login „' . $o['actor'] . '“ nach ' . count($rows) . ' Fehlversuchen',
                'source'        => 'auth_log',
                'source_known'  => true,
                'count'         => count($rows),
                'investigation' => self::STEP_LOGIN . ' Prüfen Sie anschließend, welche Änderungen dieses Konto nach dem '
                    . 'Login vorgenommen hat (Rechte, Exporte, Plugin-Installationen).',
                'label'         => 'Erfolg von ' . ($o['ip'] ?: '?') . ' nach ' . count($rows) . ' Fehlversuchen (erster: '
                    . T::de((string)$rows[0]['ts']) . ')',
                'obs_id'        => (int)$o['id'],
                'ts'            => $o['t'],
                'details'       => [
                    'Benutzer'          => $o['actor'],
                    'Login-IP'          => $o['ip'],
                    'IPs der Fehlversuche' => implode(', ', array_slice($ips, 0, 10)),
                    'IP gewechselt'     => $ips !== [] && !in_array($o['ip'], $ips, true) ? 'ja' : 'nein',
                ],
            ]);
        }
        $this->offHours($o);
    }

    /**
     * @param array<string, mixed> $o
     */
    private function offHours(array $o): void
    {
        [$from, $to] = $this->settings->businessHours();
        if (T::inWindow($o['t'], $from, $to)) {
            return;
        }
        $this->raise([
            'rule'          => 'R04',
            'key'           => 'R04:' . $o['actor'] . ':' . date('Y-m-d', $o['t']),
            'severity'      => 'mittel',
            'title'         => 'Admin-Anmeldung „' . $o['actor'] . '“ außerhalb der Arbeitszeit',
            'source'        => (string)$o['source'],
            'source_known'  => true,
            'count'         => 1,
            'count_mode'    => 'sum',
            'investigation' => 'Mit dem Kontoinhaber klären, ob die Anmeldung um ' . date('H:i', $o['t'])
                . ' Uhr beabsichtigt war. ' . self::STEP_LOGIN,
            'label'         => ((string)$o['kind'] === 'login_ok' ? 'Login' : 'Neue Sitzung') . ' um '
                . date('H:i', $o['t']) . ($o['ip'] ? ' von ' . $o['ip'] : '') . ' (Arbeitszeit ' . $from . '–' . $to . ')',
            'obs_id'        => (int)$o['id'],
            'ts'            => $o['t'],
            'details'       => ['Benutzer' => $o['actor']],
        ]);
    }

    /**
     * @param array<string, mixed> $o
     */
    private function accountCreated(array $o): void
    {
        $admin = !empty($o['d']['admin_group']);
        $this->raise([
            'rule'          => 'R05',
            'key'           => 'R05:' . $o['actor'],
            'severity'      => $admin ? 'kritisch' : 'hoch',
            'title'         => 'Neues Admin-Konto „' . $o['actor'] . '“' . ($admin ? ' mit Administratorrechten' : ''),
            'source'        => 'accounts',
            'source_known'  => true,
            'count'         => 1,
            'investigation' => self::STEP_ACCOUNT,
            'label'         => 'Konto angelegt (Gruppe ' . (int)($o['d']['group'] ?? 0) . ')'
                . (!empty($o['d']['by']) ? ', angelegt von ' . $o['d']['by'] : ', Urheber unbekannt'),
            'obs_id'        => (int)$o['id'],
            'ts'            => $o['t'],
            'details'       => ['Konto' => $o['actor'], 'Gruppe' => (int)($o['d']['group'] ?? 0), 'Angelegt von' => ($o['d']['by'] ?? '') ?: 'unbekannt'],
        ]);
    }

    /**
     * @param array<string, mixed> $o
     */
    private function privilege(array $o): void
    {
        $d = $o['d'];
        if ((string)$o['kind'] === 'account_group_changed') {
            $this->raise([
                'rule'          => 'R06',
                'key'           => 'R06:' . $o['actor'],
                'severity'      => !empty($d['to_admin_group']) ? 'kritisch' : 'hoch',
                'title'         => 'Rechtegruppe von „' . $o['actor'] . '“ geändert',
                'source'        => 'accounts',
                'source_known'  => true,
                'count'         => 1,
                'investigation' => self::STEP_ACCOUNT,
                'label'         => 'Gruppe ' . (int)$d['from'] . ' → ' . (int)$d['to']
                    . (!empty($d['by']) ? ' (durch ' . $d['by'] . ')' : ''),
                'obs_id'        => (int)$o['id'],
                'ts'            => $o['t'],
                'details'       => ['Konto' => $o['actor'], 'Von Gruppe' => (int)$d['from'], 'Zu Gruppe' => (int)$d['to']],
            ]);

            return;
        }
        $this->raise([
            'rule'          => 'R06',
            'key'           => 'R06:' . $o['actor'],
            'severity'      => 'hoch',
            'title'         => 'Rechte der Admin-Gruppe ' . (int)$d['group'] . ' geändert',
            'source'        => 'accounts',
            'source_known'  => true,
            'count'         => count($d['added'] ?? []) + count($d['removed'] ?? []),
            'investigation' => self::STEP_ACCOUNT,
            'label'         => '+' . count($d['added'] ?? []) . ' / −' . count($d['removed'] ?? []) . ' Rechte',
            'obs_id'        => (int)$o['id'],
            'ts'            => $o['t'],
            'details'       => [
                'Hinzugefügt' => implode(', ', array_slice($d['added'] ?? [], 0, 20)),
                'Entfernt'    => implode(', ', array_slice($d['removed'] ?? [], 0, 20)),
                'Mitglieder'  => implode(', ', $d['members'] ?? []),
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $o
     */
    private function accountModified(array $o): void
    {
        $map = [
            'account_reactivated'  => ['hoch', 'Admin-Konto „%s“ reaktiviert'],
            'account_2fa_disabled' => ['hoch', 'Zwei-Faktor-Anmeldung für „%s“ deaktiviert'],
            'account_renamed'      => ['mittel', 'Admin-Konto umbenannt in „%s“'],
            'account_deleted'      => ['mittel', 'Admin-Konto „%s“ gelöscht'],
        ];
        [$sev, $title] = $map[(string)$o['kind']];
        $this->raise([
            'rule'          => 'R07',
            'key'           => 'R07:' . $o['kind'] . ':' . $o['actor'],
            'severity'      => $sev,
            'title'         => sprintf($title, $o['actor']),
            'source'        => 'accounts',
            'source_known'  => true,
            'count'         => 1,
            'investigation' => self::STEP_ACCOUNT,
            'label'         => sprintf($title, $o['actor']) . (!empty($o['d']['by']) ? ' (durch ' . $o['d']['by'] . ')' : ''),
            'obs_id'        => (int)$o['id'],
            'ts'            => $o['t'],
            'details'       => array_filter(['Konto' => $o['actor'], 'Vorher' => $o['d']['from'] ?? null]),
        ]);
    }

    /**
     * @param array<string, mixed> $o
     */
    private function access(array $o): void
    {
        $api = (string)$o['kind'] === 'api_key_added';
        $this->raise([
            'rule'          => 'R08',
            'key'           => 'R08:' . $o['kind'],
            'severity'      => 'hoch',
            'title'         => $api ? 'Neuer REST-API-Schlüssel angelegt' : 'Zugangsdaten des Wawi-Sync-Benutzers geändert',
            'source'        => 'api',
            'source_known'  => true,
            'count'         => max(1, (int)$o['volume']),
            'investigation' => $api
                ? 'Prüfen Sie unter Backend → REST-API, wer den Schlüssel angelegt hat und welche Rechte er hat. '
                    . 'Einzelne API-Abrufe sind nur im Webserver-Access-Log sichtbar.'
                : 'Prüfen Sie, ob die Änderung in der JTL-Wawi (Onlineshop-Anbindung) beabsichtigt war. '
                    . self::STEP_TRANSFER,
            'label'         => $api ? count($o['d']['ids'] ?? []) . ' neue(r) Schlüssel' : 'Sync-Benutzername geändert',
            'obs_id'        => (int)$o['id'],
            'ts'            => $o['t'],
        ]);
    }

    /**
     * Transfers (dbeS pulls) and exports: expected-job matching and privilege correlation.
     *
     * @param array<string, mixed> $o
     */
    private function transfer(array $o): void
    {
        $source = (string)$o['source'];
        $scope  = (string)$o['scope'];
        $vol    = (int)$o['volume'];
        $scopeL = ExpectedJobs::SCOPES[$scope] ?? $scope;
        $known  = $source !== 'unbekannt' && $source !== '';
        $this->correlatePrivilege($o);

        $jobs   = (new ExpectedJobs($this->store->db()))->active();
        $result = ExpectedJobs::evaluate($jobs, $source, $scope, $o['t'], function (array $job) use ($o, $source, $scope): int {
            return (int)$this->store->db()->val(
                'SELECT COALESCE(SUM(volume), 0) FROM ' . Schema::OBSERVATION . ' WHERE kind = :k AND source = :s AND scope = :sc
                    AND ts >= :f AND ts <= :t AND id <= :id',
                [
                    'k' => $o['kind'], 's' => $source, 'sc' => $scope,
                    'f' => T::fmt($o['t'] - (int)$job['window_minutes'] * 60), 't' => $o['ts'], 'id' => $o['id'],
                ]
            );
        });
        $period = isset($o['d']['from']) ? T::de((string)$o['d']['from']) . ' – ' . T::de((string)$o['d']['to']) : T::de((string)$o['ts']);
        $job    = $result['job'];
        switch ($result['status']) {
            case 'erwartet':
                return;
            case 'volumen_ueberschritten':
                $win = max(1, (int)$job['window_minutes'] * 60);
                $this->raise([
                    'rule'          => 'R09',
                    'key'           => 'R09:' . $job['id'] . ':' . intdiv($o['t'], $win),
                    'severity'      => 'hoch',
                    'title'         => 'Job „' . $job['name'] . '“: ' . $result['window_volume'] . ' ' . $scopeL
                        . ' statt max. ' . $job['max_volume'],
                    'source'        => $source,
                    'source_known'  => $known,
                    'count'         => $result['window_volume'],
                    'investigation' => self::STEP_TRANSFER,
                    'label'         => $vol . ' ' . $scopeL . ' im Zeitraum ' . $period . ' (Fenster ' . $job['window_minutes'] . ' Min.)',
                    'obs_id'        => (int)$o['id'],
                    'ts'            => $o['t'],
                    'details'       => ['Job' => $job['name'], 'Erlaubt' => (int)$job['max_volume'], 'Beobachtet' => $result['window_volume']],
                ]);

                return;
            case 'zeit_ausserhalb':
                $this->raise([
                    'rule'          => 'R10',
                    'key'           => 'R10:' . $job['id'] . ':' . date('Y-m-d', $o['t']),
                    'severity'      => $vol >= $this->settings->int('bulk_threshold') ? 'hoch' : 'mittel',
                    'title'         => 'Übertragung außerhalb des Zeitfensters von „' . $job['name'] . '“',
                    'source'        => $source,
                    'source_known'  => $known,
                    'count'         => $vol,
                    'count_mode'    => 'sum',
                    'investigation' => self::STEP_TRANSFER,
                    'label'         => $vol . ' ' . $scopeL . ' im Zeitraum ' . $period . ' (erlaubt: Tage ' . $job['weekdays']
                        . ', ' . $job['time_from'] . '–' . $job['time_to'] . ')',
                    'obs_id'        => (int)$o['id'],
                    'ts'            => $o['t'],
                ]);

                return;
        }
        if (!$known) {
            $this->raise([
                'rule'          => 'R12',
                'key'           => 'R12:' . $scope . ':' . date('Y-m-d', $o['t']),
                'severity'      => 'hoch',
                'title'         => $vol . ' ' . $scopeL . ' abgerufen – Quelle unbekannt',
                'source'        => 'unbekannt',
                'source_known'  => false,
                'count'         => $vol,
                'count_mode'    => 'sum',
                'investigation' => 'Quelle unbekannt: Im Zeitraum wurde kein JTL-Wawi-Abgleich beobachtet. '
                    . self::STEP_TRANSFER . ' Ist ein ERP/Fremdsystem angebunden, legen Sie dafür einen erwarteten Job an.',
                'label'         => $vol . ' ' . $scopeL . ' als abgeholt markiert, Zeitraum ' . $period,
                'obs_id'        => (int)$o['id'],
                'ts'            => $o['t'],
                'details'       => ['Quelle' => 'unbekannt (kein Wawi-Abgleich im Zeitraum)'],
            ]);

            return;
        }
        [$bf, $bt] = $this->settings->businessHours();
        $bulk      = $vol >= $this->settings->int('bulk_threshold');
        $offHours  = !T::inWindow($o['t'], $bf, $bt);
        if (!$bulk && !$offHours) {
            return;
        }
        $this->raise([
            'rule'          => 'R11',
            'key'           => 'R11:' . $source . ':' . $scope . ':' . date('Y-m-d', $o['t']),
            'severity'      => $bulk ? 'mittel' : 'niedrig',
            'title'         => ($bulk ? 'Massenübertragung' : 'Übertragung außerhalb der Arbeitszeit') . ': ' . $vol . ' '
                . $scopeL . ' (' . (ExpectedJobs::SOURCES[$source] ?? $source) . ')',
            'source'        => $source,
            'source_known'  => true,
            'count'         => $vol,
            'count_mode'    => 'sum',
            'investigation' => 'Kein erwarteter Job definiert. Ist die Übertragung regulär, legen Sie unter „Erwartete Jobs“ '
                . 'Umfang, Zeitfenster und Höchstmenge fest. ' . self::STEP_TRANSFER,
            'label'         => $vol . ' ' . $scopeL . ', Zeitraum ' . $period,
            'obs_id'        => (int)$o['id'],
            'ts'            => $o['t'],
        ]);
    }

    /**
     * R13: actor gained privileges recently and now moves data.
     *
     * @param array<string, mixed> $o
     */
    private function correlatePrivilege(array $o): void
    {
        $actor = (string)$o['actor'];
        if ($actor === '') {
            return;
        }
        $db    = $this->store->db();
        $from  = T::fmt($o['t'] - $this->settings->int('new_priv_window_h') * 3600);
        $kinds = $actor === 'Wawi-Sync'
            ? "('sync_login_changed')"
            : "('account_created', 'account_group_changed', 'account_reactivated', 'account_2fa_disabled')";
        $priv  = $db->one(
            'SELECT * FROM ' . Schema::OBSERVATION . ' WHERE kind IN ' . $kinds . ' AND actor = :a
                AND ts >= :f AND ts <= :t ORDER BY id DESC LIMIT 1',
            ['a' => $actor, 'f' => $from, 't' => $o['ts']]
        );
        if ($priv === null && $actor !== 'Wawi-Sync') {
            $priv = $db->one(
                'SELECT * FROM ' . Schema::OBSERVATION . " WHERE kind = 'group_permissions_changed' AND data LIKE :m
                    AND ts >= :f AND ts <= :t ORDER BY id DESC LIMIT 1",
                ['m' => '%' . json_encode($actor, JSON_UNESCAPED_UNICODE) . '%', 'f' => $from, 't' => $o['ts']]
            );
        }
        if ($priv === null) {
            return;
        }
        $scopeL = ExpectedJobs::SCOPES[(string)$o['scope']] ?? (string)$o['scope'];
        $this->raise([
            'rule'          => 'R13',
            'key'           => 'R13:' . $actor,
            'severity'      => 'kritisch',
            'title'         => 'Neu berechtigtes Konto „' . $actor . '“ überträgt ' . (int)$o['volume'] . ' ' . $scopeL,
            'source'        => (string)$o['source'] ?: 'unbekannt',
            'source_known'  => (string)$o['source'] !== 'unbekannt',
            'count'         => (int)$o['volume'],
            'count_mode'    => 'sum',
            'investigation' => 'Sofort prüfen: Wer hat die Rechte vergeben (Benutzerverwaltung) und war der Export beauftragt? '
                . 'Exportdateien unter /export/ sichern (nicht löschen), Access-Log auf Downloads prüfen. ' . self::STEP_ACCOUNT,
            'label'         => (string)$o['kind'] === 'export'
                ? 'Export gestartet (' . (int)$o['volume'] . ' ' . $scopeL . '), ' . T::de((string)$priv['ts']) . ': ' . $priv['kind']
                : 'Abruf ' . (int)$o['volume'] . ' ' . $scopeL . ' nach ' . $priv['kind'] . ' am ' . T::de((string)$priv['ts']),
            'obs_id'        => (int)$o['id'],
            'ts'            => $o['t'],
            'details'       => ['Rechteänderung' => $priv['kind'] . ' am ' . T::de((string)$priv['ts']), 'Konto' => $actor],
        ]);
    }
}
