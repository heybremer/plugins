<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

final class Settings
{
    /**
     * key => [default, label, type(int|str|bool), min, max]
     */
    public const DEFS = [
        'brute_threshold'       => [5, 'Fehlversuche bis Alarm (gleicher Benutzer oder IP)', 'int', 2, 100],
        'brute_window_min'      => [15, 'Zeitfenster Fehlversuche (Minuten)', 'int', 1, 1440],
        'fts_threshold'         => [3, 'Fehlversuche vor erfolgreichem Login bis Alarm', 'int', 1, 100],
        'fts_window_min'        => [60, 'Zeitfenster Fehlversuch → Erfolg (Minuten)', 'int', 1, 1440],
        'new_priv_window_h'     => [72, 'Konto gilt als „neu berechtigt“ (Stunden)', 'int', 1, 720],
        'bulk_threshold'        => [500, 'Massenübertragung ab Datensätzen (ohne erwarteten Job)', 'int', 1, 1000000],
        'business_hours'        => ['06:00-21:00', 'Übliche Arbeitszeit (HH:MM-HH:MM)', 'str', 0, 0],
        'coverage_threshold'    => [70, 'Mindest-Prüfabdeckung für eine Bewertung (%)', 'int', 1, 100],
        'stale_hours'           => [26, 'Prüfung gilt als veraltet nach (Stunden)', 'int', 1, 720],
        'check_max_age_h'       => [48, 'Kontrollergebnis gilt als aktuell (Stunden)', 'int', 1, 720],
        'bulletin_max_age_h'    => [72, 'Sicherheitsmeldungen gelten als aktuell (Stunden)', 'int', 1, 720],
        'online_bulletins'      => [1, 'Sicherheitsmeldungen von festen Quellen laden (OSV, php.net)', 'bool', 0, 1],
        'web_checks'            => [1, 'Eigene Shop-Antworten prüfen (Header, Cookies, öffentliche Dateien)', 'bool', 0, 1],
        'ip_mode'               => ['voll', 'IP-Adressen speichern (voll|gekuerzt)', 'str', 0, 0],
        'retention_obs_days'    => [90, 'Aufbewahrung Beobachtungen (Tage)', 'int', 7, 3650],
        'retention_event_days'  => [365, 'Aufbewahrung abgeschlossener Verdachtsfälle (Tage)', 'int', 30, 3650],
        'retention_audit_days'  => [730, 'Aufbewahrung Audit-Log (Tage)', 'int', 30, 3650],
        'batch_seconds'         => [3, 'Zeitbudget je Hintergrund-Schritt (Sekunden)', 'int', 1, 20],
        'batch_files'           => [400, 'Dateien je Hintergrund-Schritt', 'int', 20, 5000],
        'mail_enabled'          => [0, 'E-Mail bei neuen kritischen Verdachtsfällen', 'bool', 0, 1],
        'mail_to'               => ['', 'E-Mail-Empfänger', 'str', 0, 0],
        'mail_rate_min'         => [60, 'Höchstens eine E-Mail je (Minuten)', 'int', 5, 1440],
        'confirmers'            => ['', 'Zusätzliche Admin-Logins, die „Bestätigt“ setzen dürfen (Komma)', 'str', 0, 0],
    ];

    /** @var array<string, string>|null */
    private ?array $cache = null;

    public function __construct(private Db $db)
    {
    }

    public function int(string $k): int
    {
        return (int)$this->raw($k);
    }

    public function str(string $k): string
    {
        return (string)$this->raw($k);
    }

    public function bool(string $k): bool
    {
        return $this->int($k) === 1;
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        $out = [];
        foreach (array_keys(self::DEFS) as $k) {
            $out[$k] = (string)$this->raw($k);
        }

        return $out;
    }

    /**
     * Validates and stores; returns error text or null.
     */
    public function set(string $k, string $v): ?string
    {
        if (!isset(self::DEFS[$k])) {
            return 'Unbekannte Einstellung';
        }
        [, $label, $type, $min, $max] = self::DEFS[$k];
        $v = trim($v);
        if ($type === 'int' || $type === 'bool') {
            if (!preg_match('/^\d+$/', $v) || (int)$v < $min || (int)$v > $max) {
                return $label . ': Wert ' . $min . '–' . $max . ' erwartet';
            }
        } elseif ($k === 'business_hours' && !preg_match('/^\d{1,2}:\d{2}-\d{1,2}:\d{2}$/', $v)) {
            return $label . ': Format HH:MM-HH:MM';
        } elseif ($k === 'ip_mode' && !in_array($v, ['voll', 'gekuerzt'], true)) {
            return $label . ': voll oder gekuerzt';
        } elseif ($k === 'mail_to' && $v !== '' && filter_var($v, FILTER_VALIDATE_EMAIL) === false) {
            return $label . ': ungültige Adresse';
        } elseif (mb_strlen($v) > 500) {
            return $label . ': zu lang';
        }
        $this->db->exec('DELETE FROM ' . Schema::SETTING . ' WHERE k = :k', ['k' => $k]);
        $this->db->insert(Schema::SETTING, ['k' => $k, 'v' => $v]);
        $this->cache = null;

        return null;
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function businessHours(): array
    {
        $p = explode('-', $this->str('business_hours'));

        return [trim($p[0] ?? '06:00'), trim($p[1] ?? '21:00')];
    }

    private function raw(string $k): string|int
    {
        if ($this->cache === null) {
            $this->cache = [];
            foreach ($this->db->all('SELECT k, v FROM ' . Schema::SETTING) as $r) {
                $this->cache[(string)$r['k']] = (string)$r['v'];
            }
        }

        return $this->cache[$k] ?? (self::DEFS[$k][0] ?? '');
    }
}
