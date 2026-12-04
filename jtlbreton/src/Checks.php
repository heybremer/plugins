<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Passive, read-only checks. Never modifies files, settings or accounts.
 */
final class Checks
{
    private const OWNER_HOST  = 'Hosting/Server-Admin';
    private const OWNER_SHOP  = 'Shop-Administrator';
    private const OWNER_DEV   = 'Entwickler/Agentur';

    /** @var array{status: int, headers: array<string, string[]>, body: string}|null|false */
    private array|null|false $home = false;

    public function __construct(
        private Store $store,
        private Env $env,
        private Settings $settings,
        private Advisories $adv,
        private Inventory $inv,
        private Http $http
    ) {
        $host = (string)parse_url($env->shopUrl, PHP_URL_HOST);
        if ($host !== '') {
            $this->http->allowHost($host);
        }
    }

    /**
     * @return string[] check ids handled here
     */
    public static function ids(): array
    {
        return array_values(array_filter(array_keys(Score::CHECKS), static fn(string $id): bool => !str_starts_with($id, 'integrity_')));
    }

    /**
     * @return array<string, mixed>
     */
    public function run(string $id, int $now): array
    {
        $method = lcfirst(str_replace('_', '', ucwords($id, '_')));
        try {
            return $this->$method($now);
        } catch (\Throwable $e) {
            return $this->result($id, false, null, 'Prüfung fehlgeschlagen: ' . $e->getMessage());
        }
    }

    /**
     * @param array<int, array<string, mixed>> $findings
     * @return array<string, mixed>
     */
    private function result(string $id, bool $measured, ?bool $passed, string $note, array $findings = [], bool $applicable = true): array
    {
        return compact('id', 'applicable', 'measured', 'passed', 'note', 'findings');
    }

    private function branch(string $v): string
    {
        $p = explode('.', $v);

        return ($p[0] ?? '0') . '.' . ($p[1] ?? '0');
    }

    // ---------------------------------------------------------------- versions

    /**
     * Next branch above the current one with at least one more year of security support.
     */
    private function suggestBranch(string $branch, int $now): string
    {
        $eol = $this->adv->phpEol()['branches'];
        uksort($eol, 'version_compare');
        foreach ($eol as $b => $date) {
            if (version_compare((string)$b, $branch, '>') && (int)strtotime($date) >= $now + 365 * 86400) {
                return (string)$b;
            }
        }

        return 'eine unterstützte Version';
    }

    private function phpEol(int $now): array
    {
        $branch = $this->branch($this->env->phpVersion);
        $eol    = $this->adv->phpEol();
        $date   = $eol['branches'][$branch] ?? null;
        $live   = $this->adv->phpLatest($branch, $now);
        if ($date === null && $live === null) {
            return $this->result('php_eol', false, null, 'Unbekannt: Kein Supportdatum für PHP ' . $branch . ' bekannt.');
        }
        $eolTs     = $date !== null ? strtotime($date . ' 23:59:59') : null;
        $supported = $live !== null ? in_array($branch, $live['supported'], true) : ($eolTs !== null && $eolTs >= $now);
        $src       = $live !== null ? 'php.net Release-JSON (abgerufen ' . T::de($live['fetched']) . ')'
            : 'php.net/supported-versions.php (Stand ' . $eol['retrieved'] . ')';
        $adv       = ['source' => $src, 'url' => 'https://www.php.net/supported-versions.php', 'date' => $eol['retrieved'],
            'current' => $this->env->phpVersion, 'fixed' => 'PHP-Zweig mit Sicherheitssupport', 'id' => 'PHP ' . $branch . ' EOL ' . ($date ?? '?')];
        if (!$supported) {
            return $this->result('php_eol', true, false, 'PHP ' . $branch . ' erhält keine Sicherheitsupdates mehr.', [
                FindingStore::make(
                    'php_eol:' . $branch,
                    'php_eol',
                    'kritisch',
                    'PHP ' . $this->env->phpVersion,
                    'PHP auf ' . $this->suggestBranch($branch, $now) . ' umstellen (Kompatibilität mit JTL-Shop ' . $this->env->shopVersion . ' prüfen).',
                    'Installiert: PHP ' . $this->env->phpVersion . '. Sicherheitssupport für ' . $branch . ' endete am ' . ($date ?? '?') . '. Quelle: ' . $src,
                    'Für diese PHP-Version werden bekannte Sicherheitslücken nicht mehr behoben.',
                    'Nach der Umstellung „Erneut prüfen“ klicken: PHP-Version muss in der Liste der unterstützten Zweige stehen.',
                    $adv + ['owner' => self::OWNER_HOST]
                ),
            ]);
        }
        $findings = [];
        $days     = $eolTs !== null ? (int)floor(($eolTs - $now) / 86400) : null;
        if ($days !== null && $days <= 90) {
            $findings[] = FindingStore::make(
                'php_eol_soon:' . $branch,
                'php_eol',
                $days <= 30 ? 'hoch' : 'mittel',
                'PHP ' . $this->env->phpVersion,
                'PHP auf ' . $this->suggestBranch($branch, $now) . ' umstellen – Support für ' . $branch . ' endet in ' . $days . ' Tagen.',
                'Sicherheitssupport für PHP ' . $branch . ' endet am ' . $date . '. Quelle: ' . $src,
                'Nach diesem Datum werden Lücken in PHP ' . $branch . ' nicht mehr geschlossen.',
                'Nach der Umstellung „Erneut prüfen“: PHP-Zweig muss ein späteres Supportende haben.',
                $adv + ['owner' => self::OWNER_HOST]
            );
        }

        return $this->result('php_eol', true, true, 'PHP ' . $branch . ' wird bis ' . ($date ?? '?') . ' unterstützt.', $findings);
    }

    private function phpPatch(int $now): array
    {
        $branch = $this->branch($this->env->phpVersion);
        $live   = $this->adv->phpLatest($branch, $now);
        if ($live === null) {
            return $this->result('php_patch', false, null, 'Unbekannt: php.net nicht erreichbar oder Abruf deaktiviert.');
        }
        $cur = Advisories::normVersion($this->env->phpVersion);
        if (version_compare($cur, $live['version'], '>=')) {
            return $this->result('php_patch', true, true, 'PHP ' . $cur . ' ist der aktuelle Stand im Zweig ' . $branch . '.');
        }

        return $this->result('php_patch', true, false, 'PHP ' . $live['version'] . ' verfügbar.', [
            FindingStore::make(
                'php_patch:' . $branch,
                'php_patch',
                $live['security'] ? 'hoch' : 'mittel',
                'PHP ' . $cur,
                'PHP auf ' . $live['version'] . ' aktualisieren.',
                'Installiert ' . $cur . ', aktuell ' . $live['version'] . ' vom ' . $live['date']
                    . ($live['security'] ? ' (von php.net als Sicherheitsrelease markiert)' : ''),
                'Patch-Releases schließen bekannte Fehler und Sicherheitslücken.',
                '„Erneut prüfen“: installierte PHP-Version muss ≥ ' . $live['version'] . ' sein.',
                ['source' => 'php.net Release-JSON', 'url' => self::phpUrl($branch), 'date' => $live['date'],
                    'current' => $cur, 'fixed' => $live['version'], 'id' => 'PHP ' . $live['version'], 'owner' => self::OWNER_HOST]
            ),
        ]);
    }

    private static function phpUrl(string $branch): string
    {
        return Advisories::PHP_JSON . $branch;
    }

    private function jtlAdvisory(int $now): array
    {
        $v    = $this->env->shopVersion;
        $meta = $this->adv->localMeta();
        $hits = $this->adv->matchLocal('jtl-shop', $v);
        if ($this->adv->local() === [] || $meta['updated'] === '') {
            return $this->result('jtl_advisory', false, null, 'Unbekannt: Keine geprüfte Sicherheitsquelle für JTL-Shop ' . $v
                . ' hinterlegt (data/advisories.json).');
        }
        $findings = [];
        foreach ($hits as $a) {
            $findings[] = $this->advisoryFinding('jtl_advisory', 'jtl-shop', 'JTL-Shop', $v, $a, self::OWNER_SHOP);
        }

        return $this->result('jtl_advisory', true, $findings === [], $findings === []
            ? 'Keine Meldung für JTL-Shop ' . $v . ' (Stand ' . $meta['updated'] . ').'
            : count($findings) . ' Meldung(en) betreffen JTL-Shop ' . $v . '.', $findings);
    }

    private function pluginAdvisory(int $now): array
    {
        $meta = $this->adv->localMeta();
        if ($this->adv->local() === [] || $meta['updated'] === '') {
            return $this->result('plugin_advisory', false, null, 'Unbekannt: Keine geprüfte Sicherheitsquelle für Plugins hinterlegt. '
                . count($this->inv->plugins()) . ' Plugins inventarisiert.');
        }
        $findings = [];
        foreach ($this->inv->plugins() as $p) {
            foreach ($this->adv->matchLocal('plugin:' . $p['id'], $p['version']) as $a) {
                $findings[] = $this->advisoryFinding('plugin_advisory', 'plugin:' . $p['id'], 'Plugin ' . $p['name'], $p['version'], $a, self::OWNER_SHOP);
            }
        }

        return $this->result('plugin_advisory', true, $findings === [], $findings === []
            ? 'Keine Meldung für installierte Plugin-Versionen (Stand ' . $meta['updated'] . ').'
            : count($findings) . ' Plugin-Meldung(en).', $findings);
    }

    /**
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     */
    private function advisoryFinding(string $check, string $comp, string $name, string $cur, array $a, string $owner): array
    {
        $fixed = $a['fixed'] ?? null;

        return FindingStore::make(
            $check . ':' . $comp . ':' . $a['id'],
            $check,
            (string)($a['severity'] ?? 'hoch') ?: 'hoch',
            $name . ' ' . $cur,
            $fixed ? $name . ' auf ' . $fixed . ' aktualisieren.' : $name . ': Herstellerhinweis zu ' . $a['id'] . ' umsetzen.',
            $a['id'] . ': ' . ($a['title'] ?? '') . ' – betroffen ' . $a['range'],
            'Für diese Version ist eine Sicherheitslücke öffentlich bekannt.',
            '„Erneut prüfen“: installierte Version muss ≥ ' . ($fixed ?? 'Fix-Version') . ' sein.',
            ['source' => (string)$a['source'], 'url' => (string)$a['url'], 'date' => (string)($a['published'] ?? ''),
                'current' => $cur, 'fixed' => $fixed ?? 'Unbekannt', 'id' => (string)$a['id'], 'range' => $a['range'], 'owner' => $owner]
        );
    }

    private function composerVulns(int $now): array
    {
        $locs = $this->inv->composer();
        if ($locs === []) {
            return $this->result('composer_vulns', false, null, 'Keine composer.lock / installed.json gefunden.');
        }
        $all = [];
        foreach ($locs as $pk) {
            foreach ($pk as $n => $v) {
                if (!str_starts_with($v, 'dev-')) {
                    $all[$n . '@' . $v] = [$n, $v];
                }
            }
        }
        $findings = [];
        $sets     = [];
        foreach ($all as [$n, $v]) {
            $i = 0;
            while (isset($sets[$i][$n])) {
                ++$i;
            }
            $sets[$i][$n] = $v;
        }
        $results = [];
        $failed  = false;
        foreach ($sets as $set) {
            $r = $this->adv->osv($set, $now);
            if ($r === null) {
                $failed = true;
                continue;
            }
            foreach ($r as $n => $vulns) {
                $results[$n . '@' . $set[$n]] = $vulns;
            }
        }
        foreach ($locs as $loc => $pk) {
            foreach ($pk as $n => $v) {
                foreach ($results[$n . '@' . $v] ?? [] as $vuln) {
                    $sev        = strtolower((string)$vuln['severity']);
                    $findings[] = FindingStore::make(
                        'composer:' . $loc . ':' . $n . ':' . $vuln['id'],
                        'composer_vulns',
                        match ($sev) { 'critical' => 'kritisch', 'high' => 'hoch', 'low' => 'niedrig', default => 'mittel' },
                        $n . ' ' . $v . ' (' . $loc . ')',
                        $vuln['fixed'] ? 'Bibliothek ' . $n . ' in ' . $loc . ' auf ' . $vuln['fixed'] . ' aktualisieren.'
                            : 'Bibliothek ' . $n . ' in ' . $loc . ' ersetzen oder entfernen (kein Fix bekannt).',
                        $vuln['id'] . (($vuln['aliases'] ?? []) ? ' (' . implode(', ', $vuln['aliases']) . ')' : '') . ': '
                            . $vuln['summary'] . ' – betroffen ' . $vuln['affected'],
                        'Die installierte Version liegt im betroffenen Bereich einer veröffentlichten Sicherheitsmeldung.',
                        '„Erneut prüfen“: ' . $n . ' muss in ' . $loc . '/vendor ≥ ' . ($vuln['fixed'] ?? 'Fix') . ' sein.',
                        ['source' => 'OSV.dev', 'url' => $vuln['url'], 'date' => $vuln['published'], 'current' => $v,
                            'fixed' => $vuln['fixed'] ?? 'Unbekannt', 'id' => $vuln['id'], 'range' => $vuln['affected'],
                            'owner' => $loc === 'includes' ? self::OWNER_SHOP : self::OWNER_DEV]
                    );
                }
            }
        }
        $count = count($all);
        if ($failed && $results === []) {
            return $this->result('composer_vulns', false, null, 'Unbekannt: OSV.dev nicht erreichbar, ' . $count . ' Pakete inventarisiert.');
        }

        return $this->result(
            'composer_vulns',
            !$failed,
            $failed ? null : $findings === [],
            $count . ' Pakete in ' . count($locs) . ' Verzeichnissen geprüft' . ($failed ? ' (teilweise – OSV unvollständig)' : '') . '.',
            $findings
        );
    }

    // ---------------------------------------------------------------- configuration

    private function debug(int $now): array
    {
        $c        = $this->env->constants;
        $findings = [];
        $flags    = [
            'DEBUG_LEVEL'                => (int)($c['DEBUG_LEVEL'] ?? 0) > 0,
            'SMARTY_DEBUG_CONSOLE'       => !empty($c['SMARTY_DEBUG_CONSOLE']),
            'NICEDB_EXCEPTION_ECHO'      => !empty($c['NICEDB_EXCEPTION_ECHO']),
            'NICEDB_EXCEPTION_BACKTRACE' => !empty($c['NICEDB_EXCEPTION_BACKTRACE']),
            'PROFILE_SHOP'               => !empty($c['PROFILE_SHOP']),
            'PROFILE_QUERIES'            => !empty($c['PROFILE_QUERIES']),
            'PROFILE_QUERIES_ECHO'       => !empty($c['PROFILE_QUERIES_ECHO']),
            'PROFILE_PLUGINS'            => !empty($c['PROFILE_PLUGINS']),
            'PLUGIN_DEV_MODE'            => !empty($c['PLUGIN_DEV_MODE']),
            'TEMPLATE_DEV_MODE'          => !empty($c['TEMPLATE_DEV_MODE']),
            'SHOW_DEBUG_BAR'             => !empty($c['SHOW_DEBUG_BAR']),
        ];
        $de = strtolower((string)($c['ini.display_errors'] ?? ''));
        if (in_array($de, ['1', 'on', 'stdout', 'stderr', 'true'], true)) {
            $flags['display_errors (php.ini)'] = true;
        }
        foreach ($flags as $name => $on) {
            if (!$on) {
                continue;
            }
            $isIni      = str_contains($name, 'php.ini');
            $findings[] = FindingStore::make(
                'debug:' . $name,
                'debug',
                in_array($name, ['NICEDB_EXCEPTION_ECHO', 'PROFILE_QUERIES_ECHO', 'SMARTY_DEBUG_CONSOLE', 'display_errors (php.ini)'], true) ? 'hoch' : 'mittel',
                $isIni ? 'PHP-Konfiguration' : 'includes/config.JTL-Shop.ini.php',
                $isIni ? 'display_errors in php.ini (oder .user.ini) auf Off setzen.'
                    : $name . ' in includes/config.JTL-Shop.ini.php entfernen oder auf false/0 setzen.',
                $name . ' ist aktiv (gelesener Wert: ' . var_export($c[$name] ?? $de, true) . ').',
                'Debug-Ausgaben können SQL-Abfragen, Pfade und interne Daten an Besucher ausgeben.',
                '„Erneut prüfen“: ' . $name . ' darf nicht mehr als aktiv gemeldet werden.',
                ['owner' => $isIni ? self::OWNER_HOST : self::OWNER_SHOP]
            );
        }

        return $this->result('debug', true, $findings === [], $findings === [] ? 'Keine Debug-Schalter aktiv.' : count($findings) . ' Debug-Schalter aktiv.', $findings);
    }

    private function installDir(int $now): array
    {
        $dir = $this->env->root . 'install';
        if (!is_dir($dir)) {
            return $this->result('install_dir', true, true, 'Kein Verzeichnis install/ vorhanden.');
        }
        $obs = $this->webStatus('install/');

        return $this->result('install_dir', true, false, 'install/ vorhanden.', [
            FindingStore::make(
                'install_dir',
                'install_dir',
                $obs === 200 ? 'kritisch' : 'hoch',
                'install/',
                'Verzeichnis install/ per FTP vom Server entfernen.',
                'install/ existiert im Shop-Verzeichnis' . ($obs !== null ? ' (HTTP-Antwort auf /install/: ' . $obs . ')' : ' (Erreichbarkeit nicht geprüft)') . '.',
                'Über den Installer kann der Shop neu eingerichtet oder die Datenbank überschrieben werden.',
                '„Erneut prüfen“: install/ darf nicht mehr vorhanden sein.',
                ['owner' => self::OWNER_SHOP]
            ),
        ]);
    }

    private function writable(int $now): array
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return $this->result('writable', false, null, 'Nicht anwendbar: Windows-Server ohne POSIX-Rechte.', [], false);
        }
        $root     = $this->env->root;
        $findings = [];
        $targets  = ['', 'index.php', '.htaccess', 'includes', 'includes/config.JTL-Shop.ini.php', 'admin', 'dbeS', $this->env->pluginDir, $this->env->templateDir];
        foreach ($targets as $t) {
            $p = $root . $t;
            if (!file_exists($p)) {
                continue;
            }
            $perm = @fileperms($p);
            if ($perm !== false && ($perm & 0x0002)) {
                $findings[] = FindingStore::make(
                    'writable:' . ($t ?: '/'),
                    'writable',
                    'hoch',
                    $t ?: 'Shop-Wurzel',
                    'Schreibrecht für „alle“ bei ' . ($t ?: 'Shop-Wurzel') . ' entfernen (z. B. chmod ' . (is_dir($p) ? '755' : '644') . ').',
                    'Rechte: ' . substr(sprintf('%o', $perm), -4) . ' (für alle Benutzer schreibbar).',
                    'Andere Konten auf dem Server könnten Dateien ändern und Schadcode einschleusen.',
                    '„Erneut prüfen“: Rechte dürfen das Bit „world-writable“ nicht mehr enthalten.',
                    ['owner' => self::OWNER_HOST]
                );
            }
        }
        $cfg = $root . 'includes/config.JTL-Shop.ini.php';
        if (is_file($cfg) && is_writable($cfg)) {
            $findings[] = FindingStore::make(
                'writable:config_php_user',
                'writable',
                'niedrig',
                'includes/config.JTL-Shop.ini.php',
                'Konfigurationsdatei schreibgeschützt setzen (chmod 444 oder 440).',
                'Die Datei ist für den PHP-Prozess schreibbar.',
                'Eine Lücke in PHP-Code könnte sonst die Datenbank-Zugangsdaten überschreiben.',
                '„Erneut prüfen“: Datei darf für PHP nicht schreibbar sein.',
                ['owner' => self::OWNER_HOST]
            );
        }

        return $this->result('writable', true, $findings === [], $findings === [] ? 'Keine zu weiten Rechte gefunden.' : count($findings) . ' Auffälligkeiten.', $findings);
    }

    /**
     * Candidates on disk are only reported as public if the shop's own response confirms it.
     */
    private function webrootFiles(int $now): array
    {
        $cands = $this->webrootCandidates();
        if ($cands === []) {
            return $this->result('webroot_files', true, true, 'Keine Backup-, Log- oder Entwicklerdateien im Webroot gefunden.');
        }
        if (!$this->settings->bool('web_checks')) {
            return $this->result('webroot_files', false, null, count($cands) . ' Kandidaten auf Disk; Erreichbarkeit nicht geprüft (Web-Prüfung deaktiviert).');
        }
        $findings   = [];
        $unverified = 0;
        foreach (array_slice($cands, 0, 30) as $rel) {
            $status = $this->webStatus($rel, 'HEAD');
            if ($status === null) {
                ++$unverified;
                continue;
            }
            if ($status >= 200 && $status < 300) {
                $crit       = preg_match('/(\.sql|\.env|\.git\/|eval-stdin\.php|\.dump)/i', $rel) === 1;
                $findings[] = FindingStore::make(
                    'webroot:' . $rel,
                    'webroot_files',
                    $crit ? 'kritisch' : 'hoch',
                    $rel,
                    'Datei ' . $rel . ' aus dem Webroot entfernen oder den Zugriff per .htaccess sperren.',
                    'Auf Disk vorhanden und öffentlich abrufbar: HTTP ' . $status . ' für ' . $this->env->shopUrl . $rel,
                    'Backups, Logs und Entwicklerdateien können Zugangsdaten, Kundendaten oder Angriffsflächen enthalten.',
                    '„Erneut prüfen“: Abruf muss 403/404 liefern oder die Datei darf nicht mehr existieren.',
                    ['owner' => str_contains($rel, 'vendor/') ? self::OWNER_DEV : self::OWNER_SHOP]
                );
            }
        }
        if ($unverified > 0 && $findings === []) {
            return $this->result('webroot_files', false, null, $unverified . ' Kandidaten konnten nicht über HTTP geprüft werden.');
        }

        return $this->result(
            'webroot_files',
            true,
            $findings === [],
            count($cands) . ' Kandidaten auf Disk, ' . count($findings) . ' öffentlich erreichbar'
                . ($unverified ? ', ' . $unverified . ' nicht prüfbar' : '') . '.',
            $findings
        );
    }

    /**
     * @return string[] relative paths
     */
    public function webrootCandidates(): array
    {
        $root = $this->env->root;
        $re   = '/(\.(sql|sql\.gz|sql\.zip|dump|bak|old|orig|save|swp|tar|tar\.gz|tgz|zip|7z|rar|log)$|^\.env$|^(phpinfo|info|test)\.php$|^adminer.*\.php$)/i';
        $out  = [];
        foreach (['', 'admin/', 'includes/', 'export/', 'dbeS/', 'jtllogs/'] as $dir) {
            foreach (@scandir($root . $dir) ?: [] as $f) {
                if ($f === '.' || $f === '..' || !is_file($root . $dir . $f)) {
                    continue;
                }
                if (preg_match($re, $f)) {
                    $out[] = $dir . $f;
                }
            }
        }
        if (is_file($root . '.git/HEAD')) {
            $out[] = '.git/HEAD';
        }
        foreach (glob($root . $this->env->pluginDir . '*/vendor/phpunit/phpunit/src/Util/PHP/eval-stdin.php') ?: [] as $f) {
            $out[] = substr($f, strlen($root));
        }

        return array_values(array_unique($out));
    }

    private function cookieFlags(int $now): array
    {
        $home    = $this->home();
        $conf    = $this->env->globalConf;
        $flags   = null;
        $evid    = '';
        if ($home !== null) {
            foreach ($home['headers']['set-cookie'] ?? [] as $c) {
                if (stripos($c, 'JTLSHOP=') === 0 || preg_match('/^[A-Za-z0-9_]*SESS[A-Za-z0-9_]*=/i', $c)) {
                    $flags = [
                        'Secure'   => stripos($c, '; secure') !== false,
                        'HttpOnly' => stripos($c, '; httponly') !== false,
                        'SameSite' => stripos($c, '; samesite=') !== false,
                    ];
                    $set   = implode(', ', array_keys(array_filter($flags)));
                    $evid  = 'Beobachtet in Antwort der Startseite: ' . explode('=', $c)[0] . ' mit ' . ($set ?: 'keinen Flags');
                    break;
                }
            }
        }
        if ($flags === null && $conf !== []) {
            $secure = ($conf['global_cookie_secure'] ?? '') === 'Y'
                || (($conf['global_cookie_secure'] ?? '') === 'S' && (bool)ini_get('session.cookie_secure'));
            $http   = ($conf['global_cookie_httponly'] ?? '') === 'Y'
                || (($conf['global_cookie_httponly'] ?? '') === 'S' && (bool)ini_get('session.cookie_httponly'));
            $flags  = ['Secure' => $secure, 'HttpOnly' => $http, 'SameSite' => ($conf['global_cookie_samesite'] ?? '') !== ''
                && strtolower((string)$conf['global_cookie_samesite']) !== 'n'];
            $evid   = 'Aus JTL-Einstellungen (global_cookie_secure=' . ($conf['global_cookie_secure'] ?? '?') . ', global_cookie_httponly='
                . ($conf['global_cookie_httponly'] ?? '?') . ', global_cookie_samesite=' . ($conf['global_cookie_samesite'] ?? '?') . ').';
        }
        if ($flags === null) {
            return $this->result('cookie_flags', false, null, 'Kein Sitzungs-Cookie beobachtet und keine Einstellung lesbar.');
        }
        $missing = array_keys(array_filter($flags, static fn(bool $b): bool => !$b));
        if ($missing === []) {
            return $this->result('cookie_flags', true, true, $evid);
        }

        return $this->result('cookie_flags', true, false, $evid, [
            FindingStore::make(
                'cookie_flags',
                'cookie_flags',
                in_array('Secure', $missing, true) || in_array('HttpOnly', $missing, true) ? 'mittel' : 'niedrig',
                'Sitzungs-Cookie',
                'Im Backend unter Einstellungen → Globale Einstellungen die Cookie-Optionen ' . implode(', ', $missing) . ' auf „Ja“ stellen.',
                'Fehlend: ' . implode(', ', $missing) . '. ' . $evid,
                'Ohne diese Flags kann das Sitzungs-Cookie über unverschlüsselte Verbindungen oder per JavaScript abgegriffen werden.',
                '„Erneut prüfen“: Set-Cookie der Startseite muss ' . implode(', ', $missing) . ' enthalten.',
                ['owner' => self::OWNER_SHOP]
            ),
        ]);
    }

    private function secHeaders(int $now): array
    {
        $home = $this->home();
        if ($home === null) {
            return $this->result('sec_headers', false, null, 'Startseite nicht abrufbar (Web-Prüfung deaktiviert oder Zeitüberschreitung).');
        }
        $h    = $home['headers'];
        $csp  = implode(' ', $h['content-security-policy'] ?? []);
        $need = [
            'Strict-Transport-Security' => str_starts_with($this->env->shopUrl, 'https://') ? isset($h['strict-transport-security']) : true,
            'X-Content-Type-Options'    => stripos(implode(' ', $h['x-content-type-options'] ?? []), 'nosniff') !== false,
            'X-Frame-Options / frame-ancestors' => isset($h['x-frame-options']) || stripos($csp, 'frame-ancestors') !== false,
            'Referrer-Policy'           => isset($h['referrer-policy']),
        ];
        $missing  = array_keys(array_filter($need, static fn(bool $b): bool => !$b));
        $findings = [];
        foreach ($missing as $m) {
            $findings[] = FindingStore::make(
                'header:' . $m,
                'sec_headers',
                $m === 'Strict-Transport-Security' ? 'mittel' : 'niedrig',
                'HTTP-Header',
                'Header „' . $m . '“ in der .htaccess bzw. Serverkonfiguration ergänzen.',
                'Antwort von ' . $this->env->shopUrl . ' (HTTP ' . $home['status'] . ') enthält „' . $m . '“ nicht.',
                match ($m) {
                    'Strict-Transport-Security' => 'Ohne HSTS kann die erste Verbindung auf HTTP herabgestuft werden.',
                    'X-Content-Type-Options'    => 'Browser könnten Dateien als ausführbaren Inhalt interpretieren.',
                    'Referrer-Policy'           => 'Vollständige URLs (inkl. Parameter) werden an Dritte übertragen.',
                    default                     => 'Der Shop kann in fremde Seiten eingebettet werden (Clickjacking).',
                },
                '„Erneut prüfen“: Header muss in der Antwort der Startseite vorhanden sein.',
                ['owner' => self::OWNER_HOST]
            );
        }

        return $this->result('sec_headers', true, $missing === [], $missing === [] ? 'Alle geprüften Header vorhanden.'
            . ($csp === '' ? ' (Content-Security-Policy fehlt – empfohlen, nicht bewertet)' : '') : 'Fehlend: ' . implode(', ', $missing), $findings);
    }

    private function https(int $now): array
    {
        if (!str_starts_with($this->env->shopUrl, 'https://')) {
            return $this->result('https', true, false, 'Shop-URL ist nicht https.', [
                FindingStore::make('https:url', 'https', 'hoch', 'Shop-URL', 'Shop-URL in includes/config.JTL-Shop.ini.php auf https:// umstellen (SSL-Zertifikat vorausgesetzt).',
                    'URL_SHOP = ' . $this->env->shopUrl, 'Logins und Kundendaten würden unverschlüsselt übertragen.', '„Erneut prüfen“: Shop-URL beginnt mit https://.', ['owner' => self::OWNER_SHOP]),
            ]);
        }
        if (!$this->settings->bool('web_checks')) {
            return $this->result('https', false, null, 'Web-Prüfung deaktiviert.');
        }
        $httpUrl = 'http://' . substr($this->env->shopUrl, 8);
        $r       = $this->http->request('HEAD', $httpUrl);
        if ($r === null) {
            return $this->result('https', false, null, 'HTTP-Variante nicht abrufbar (Zeitüberschreitung oder Port 80 geschlossen).');
        }
        $loc = (string)($r['headers']['location'][0] ?? '');
        if (in_array($r['status'], [301, 302, 307, 308], true) && str_starts_with($loc, 'https://')) {
            return $this->result('https', true, true, 'http:// leitet mit ' . $r['status'] . ' auf https:// um.');
        }

        return $this->result('https', true, false, 'Keine Umleitung auf https.', [
            FindingStore::make('https:redirect', 'https', 'mittel', 'Webserver', 'Umleitung von http:// auf https:// (301) in der .htaccess einrichten.',
                'HEAD ' . $httpUrl . ' → HTTP ' . $r['status'] . ($loc ? ' Location: ' . $loc : ''),
                'Besucher und Admins können unverschlüsselt auf den Shop zugreifen.', '„Erneut prüfen“: http:// muss mit 301/308 auf https:// umleiten.', ['owner' => self::OWNER_HOST]),
        ]);
    }

    private function admin2fa(int $now): array
    {
        $db = $this->store->db();
        if (!$db->tableExists('tadminlogin')) {
            return $this->result('admin_2fa', false, null, 'Tabelle tadminlogin fehlt.');
        }
        $rows     = $db->all('SELECT cLogin, kAdminlogingruppe FROM tadminlogin WHERE bAktiv = 1 AND (b2FAauth = 0 OR b2FAauth IS NULL)');
        $findings = [];
        foreach ($rows as $r) {
            $isAdmin    = (int)$r['kAdminlogingruppe'] === $this->env->adminGroup;
            $findings[] = FindingStore::make(
                'admin_2fa:' . $r['cLogin'],
                'admin_2fa',
                $isAdmin ? 'hoch' : 'mittel',
                'Admin-Konto ' . $r['cLogin'],
                'Zwei-Faktor-Anmeldung für „' . $r['cLogin'] . '“ aktivieren (Backend → Benutzerverwaltung).',
                'Aktives Konto ohne 2FA' . ($isAdmin ? ' in der Administratorengruppe' : '') . '.',
                'Ein erratenes oder abgegriffenes Passwort reicht sonst für vollen Backend-Zugriff.',
                '„Erneut prüfen“: Konto muss b2FAauth = 1 haben.',
                ['owner' => self::OWNER_SHOP]
            );
        }

        return $this->result('admin_2fa', true, $findings === [], $findings === [] ? 'Alle aktiven Konten nutzen 2FA.' : count($findings) . ' Konten ohne 2FA.', $findings);
    }

    private function authLogging(int $now): array
    {
        $m = $this->env->loggerModes;
        if (in_array('db', $m, true) || in_array('file', $m, true)) {
            return $this->result('auth_logging', true, true, 'Admin-Logins werden protokolliert (' . implode(', ', $m) . ').');
        }

        return $this->result('auth_logging', true, false, 'Admin-Login-Protokollierung deaktiviert.', [
            FindingStore::make(
                'auth_logging',
                'auth_logging',
                'hoch',
                'JTL-Einstellung admin_login_logger_mode',
                'Einstellungen → Globale Einstellungen → „Adminloginversuche loggen?“ auf „in Datenbank“ stellen.',
                'admin_login_logger_mode = ' . ($m === [] ? 'leer' : implode(', ', $m)) . '. Nur „db“ und „file“ aktivieren das Protokoll '
                    . '(includes/src/Services/Factory.php, BackendAuthLogger).',
                'Ohne Protokoll erkennt JTLBreton keine Angriffe auf das Admin-Login und es gibt keine Spuren für eine Untersuchung.',
                '„Erneut prüfen“: Einstellung muss „db“ oder „file“ enthalten; danach erscheinen Login-Einträge unter „Quellen“.',
                ['owner' => self::OWNER_SHOP]
            ),
        ]);
    }

    // ---------------------------------------------------------------- http helpers

    /**
     * @return array{status: int, headers: array<string, string[]>, body: string}|null
     */
    private function home(): ?array
    {
        if ($this->home === false) {
            $this->home = $this->settings->bool('web_checks') ? $this->http->request('GET', $this->env->shopUrl) : null;
        }

        return $this->home;
    }

    private function webStatus(string $rel, string $method = 'HEAD'): ?int
    {
        if (!$this->settings->bool('web_checks')) {
            return null;
        }
        $path = implode('/', array_map('rawurlencode', explode('/', $rel)));
        $r    = $this->http->request($method, $this->env->shopUrl . $path);

        return $r['status'] ?? null;
    }
}
