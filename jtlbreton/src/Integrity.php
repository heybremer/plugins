<?php

declare(strict_types=1);

namespace Plugin\jtlbreton\src;

/**
 * Resumable file integrity scan.
 *  - core: JTL checksum file admin/includes/shopmd5files/<version>.csv ("md5;path"), same source as
 *    JTL's own file check (includes/src/Backend/FileCheck.php). Without it: admin-approved reference.
 *  - plugin:<dir>, template:<dir>: compared only against an admin-approved reference.
 * A scan never becomes a reference automatically.
 */
final class Integrity
{
    private const EXT        = '/\.(php\d?|phtml|phar|inc|js|mjs|tpl|twig|xml|json|ini|sh|py|pl|cgi|html?)$|(^|\/)\.htaccess$|(^|\/)\.user\.ini$/i';
    private const SKIP_DIRS  = ['.git', 'node_modules', 'templates_c', 'cache', 'logs', 'tmp', 'jtllogs', 'mediafiles', 'media', 'bilder', 'export', 'uploads'];
    private const CORE_DIRS  = ['admin', 'includes', 'dbeS'];
    private const CORE_LOCAL = ['includes/config.JTL-Shop.ini.php'];
    private const MAX_LIST   = 200;

    public function __construct(private Store $store, private Env $env, private Settings $settings, private Inventory $inv)
    {
    }

    public static function versionString(string $v): string
    {
        if (preg_match('/^(\d+)\.(\d+)\.(\d+)(?:-([a-z]+))?/i', $v, $m)) {
            return $m[1] . '-' . $m[2] . '-' . $m[3] . (isset($m[4]) && $m[4] !== '' ? '-' . strtolower($m[4]) : '');
        }

        return $v;
    }

    public function coreCsv(): string
    {
        return $this->env->root . 'admin/includes/shopmd5files/' . self::versionString($this->env->shopVersion) . '.csv';
    }

    /**
     * @return array<int, array{scope: string, version: string, base: string, algo: string, label: string}>
     */
    public function scopes(): array
    {
        $csv    = is_file($this->coreCsv());
        $scopes = [[
            'scope'   => 'core',
            'version' => $this->env->shopVersion,
            'base'    => $this->env->root,
            'algo'    => $csv ? 'md5' : 'sha256',
            'label'   => 'JTL-Shop Core ' . $this->env->shopVersion,
        ]];
        foreach ($this->inv->plugins() as $p) {
            $base = $this->env->root . $this->env->pluginDir . $p['dir'] . '/';
            if (is_dir($base)) {
                $scopes[] = ['scope' => 'plugin:' . $p['dir'], 'version' => $p['version'], 'base' => $base, 'algo' => 'sha256',
                    'label' => 'Plugin ' . $p['name'] . ' ' . $p['version']];
            }
        }
        foreach ($this->inv->templates() as $t) {
            $scopes[] = ['scope' => 'template:' . $t['dir'], 'version' => $t['version'],
                'base' => $this->env->root . $this->env->templateDir . $t['dir'] . '/', 'algo' => 'sha256',
                'label' => 'Template ' . $t['name'] . ' ' . $t['version']];
        }

        return $scopes;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function currentRun(): ?array
    {
        return $this->store->db()->one(
            'SELECT * FROM ' . Schema::RUN . " WHERE kind = 'integrity' AND status = 'running' ORDER BY id DESC LIMIT 1"
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lastDone(): ?array
    {
        return $this->store->db()->one(
            'SELECT * FROM ' . Schema::RUN . " WHERE kind = 'integrity' AND status = 'done' ORDER BY id DESC LIMIT 1"
        );
    }

    public function start(int $now): int
    {
        $db = $this->store->db();
        $db->exec('UPDATE ' . Schema::RUN . " SET status = 'aborted', finished = :f WHERE kind = 'integrity' AND status = 'running'",
            ['f' => T::fmt($now)]);

        return $db->insert(Schema::RUN, [
            'kind'      => 'integrity',
            'status'    => 'running',
            'cursor'    => json_encode(['scopes' => $this->scopes(), 'i' => 0, 'phase' => 'list']),
            'started'   => T::fmt($now),
            'heartbeat' => T::fmt($now),
        ]);
    }

    /**
     * Processes work until the deadline. Returns true when the run is complete.
     */
    public function step(int $now, float $deadline, ?int $maxBatches = null): bool
    {
        $run = $this->currentRun();
        if ($run === null) {
            return true;
        }
        $db     = $this->store->db();
        $runId  = (int)$run['id'];
        $cur    = json_decode((string)$run['cursor'], true);
        $scopes = $cur['scopes'];
        $limit  = $this->settings->int('batch_files');
        while (microtime(true) < $deadline && ($maxBatches === null || $maxBatches-- > 0)) {
            if ($cur['i'] >= count($scopes)) {
                $this->finish($runId, $scopes, $now);

                return true;
            }
            $sc = $scopes[$cur['i']];
            if ($cur['phase'] === 'list') {
                $db->exec('DELETE FROM ' . Schema::SCAN_FILE . ' WHERE run_id = :r AND scope = :s', ['r' => $runId, 's' => $sc['scope']]);
                $files = $this->listFiles($sc);
                $n     = 0;
                $tx = $db->begin();
                foreach ($files as $path) {
                    $db->insert(Schema::SCAN_FILE, ['run_id' => $runId, 'scope' => $sc['scope'], 'n' => $n++, 'path' => $path, 'hash' => null]);
                }
                $db->commit($tx);
                $cur['phase'] = 'hash';
            } else {
                $rows = $db->all(
                    'SELECT n, path FROM ' . Schema::SCAN_FILE . ' WHERE run_id = :r AND scope = :s AND hash IS NULL ORDER BY n LIMIT ' . $limit,
                    ['r' => $runId, 's' => $sc['scope']]
                );
                if ($rows === []) {
                    $cur['i']++;
                    $cur['phase'] = 'list';
                } else {
                    $tx = $db->begin();
                    foreach ($rows as $r) {
                        $abs  = $sc['base'] . $r['path'];
                        $hash = is_file($abs) && is_readable($abs) ? (string)hash_file($sc['algo'], $abs) : '';
                        $db->update(Schema::SCAN_FILE, ['hash' => $hash], ['run_id' => $runId, 'scope' => $sc['scope'], 'n' => (int)$r['n']]);
                        if (microtime(true) >= $deadline) {
                            break;
                        }
                    }
                    $db->commit($tx);
                }
            }
            $db->update(Schema::RUN, ['cursor' => json_encode($cur), 'heartbeat' => T::fmt(time())], ['id' => $runId]);
        }

        return false;
    }

    /**
     * @param array{scope: string, base: string, algo: string} $sc
     * @return string[]
     */
    public function listFiles(array $sc): array
    {
        $files = [];
        if ($sc['scope'] === 'core') {
            if ($sc['algo'] === 'md5') {
                foreach ($this->readCsv($this->coreCsv()) as $path => $_) {
                    $files[$path] = true;
                }
            }
            foreach (glob($sc['base'] . '*.php') ?: [] as $f) {
                $files[basename($f)] = true;
            }
            foreach (self::CORE_DIRS as $d) {
                foreach ($this->walk($sc['base'], $d) as $f) {
                    $files[$f] = true;
                }
            }
            foreach (self::CORE_LOCAL as $l) {
                unset($files[$l]);
            }
        } else {
            foreach ($this->walk($sc['base'], '') as $f) {
                $files[$f] = true;
            }
        }
        $list = array_keys($files);
        sort($list, SORT_STRING);

        return $list;
    }

    /**
     * @return string[] relative paths of code-like files below $base/$sub
     */
    private function walk(string $base, string $sub): array
    {
        $out   = [];
        $start = rtrim($base . $sub, '/');
        if (!is_dir($start)) {
            return [];
        }
        $stack = [$start];
        while ($stack !== []) {
            $dir = array_pop($stack);
            foreach (@scandir($dir) ?: [] as $e) {
                if ($e === '.' || $e === '..') {
                    continue;
                }
                $p = $dir . '/' . $e;
                if (is_link($p)) {
                    continue;
                }
                if (is_dir($p)) {
                    if (!in_array(strtolower($e), self::SKIP_DIRS, true)) {
                        $stack[] = $p;
                    }
                    continue;
                }
                $rel = substr($p, strlen($base));
                if (preg_match(self::EXT, $rel)) {
                    $out[] = str_replace('\\', '/', $rel);
                }
            }
        }

        return $out;
    }

    /**
     * @return array<string, string> path => md5
     */
    public function readCsv(string $file): array
    {
        $out = [];
        foreach (explode("\n", (string)@file_get_contents($file)) as $line) {
            $line = trim($line);
            if ($line === '' || !str_contains($line, ';')) {
                continue;
            }
            [$hash, $path] = explode(';', $line, 2);
            $out[$path] = strtolower($hash);
        }

        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $scopes
     */
    private function finish(int $runId, array $scopes, int $now): void
    {
        $db = $this->store->db();
        $db->update(Schema::RUN, ['status' => 'done', 'finished' => T::fmt($now), 'heartbeat' => T::fmt($now)], ['id' => $runId]);
        foreach ($db->all('SELECT id FROM ' . Schema::RUN . " WHERE kind = 'integrity' AND status IN ('done', 'aborted') AND id < :r ORDER BY id DESC",
            ['r' => $runId]) as $i => $old) {
            if ($i >= 1) {
                $db->exec('DELETE FROM ' . Schema::SCAN_FILE . ' WHERE run_id = :r', ['r' => (int)$old['id']]);
            }
        }
        $csvHash = is_file($this->coreCsv()) ? (string)md5_file($this->coreCsv()) : '';
        $prevCsv = $this->store->snapshot('core_csv_hash:' . $this->env->shopVersion);
        if ($prevCsv === null && $csvHash !== '') {
            $this->store->setSnapshot('core_csv_hash:' . $this->env->shopVersion, $csvHash, $now);
        }
        $this->store->setSnapshot('integrity_scopes', json_encode($scopes) ?: '[]', $now);
        $this->store->audit($now, 'system', 'integrity_scan', 'Lauf #' . $runId, count($scopes) . ' Bereiche geprüft');
    }

    /**
     * Compares the last completed run with references and returns the two check results.
     *
     * @return array{core: array<string, mixed>, ext: array<string, mixed>, scopes: array<int, array<string, mixed>>}|null
     */
    public function evaluate(int $now): ?array
    {
        $run = $this->lastDone();
        if ($run === null) {
            return null;
        }
        $runId  = (int)$run['id'];
        $scopes = json_decode((string)$run['cursor'], true)['scopes'] ?? [];
        $out    = [];
        foreach ($scopes as $sc) {
            $out[] = $this->compareScope($runId, $sc);
        }
        $core = $this->coreResult($out[0] ?? null);
        $ext  = $this->extResult(array_slice($out, 1));

        return ['core' => $core, 'ext' => $ext, 'scopes' => $out, 'run_id' => $runId, 'finished' => (string)$run['finished']];
    }

    /**
     * @param array<string, mixed> $sc
     * @return array<string, mixed>
     */
    public function compareScope(int $runId, array $sc): array
    {
        $db      = $this->store->db();
        $current = [];
        foreach ($db->all('SELECT path, hash FROM ' . Schema::SCAN_FILE . ' WHERE run_id = :r AND scope = :s', ['r' => $runId, 's' => $sc['scope']]) as $r) {
            $current[(string)$r['path']] = (string)$r['hash'];
        }
        $res = $sc + ['run_id' => $runId, 'files' => count($current), 'added' => [], 'deleted' => [], 'changed' => [],
            'status' => 'ok', 'reference' => null];
        if ($sc['scope'] === 'core' && $sc['algo'] === 'md5') {
            $ref = $this->readCsv($this->coreCsv());
            $res['reference'] = ['type' => 'jtl_csv', 'file' => 'admin/includes/shopmd5files/' . basename($this->coreCsv()),
                'csv_hash' => (string)md5_file($this->coreCsv()),
                'csv_hash_first' => $this->store->snapshot('core_csv_hash:' . $this->env->shopVersion)];
            if ($res['reference']['csv_hash_first'] !== null && $res['reference']['csv_hash_first'] !== $res['reference']['csv_hash']) {
                $res['status'] = 'referenz_manipuliert';
            }
        } else {
            $refRow = $db->one('SELECT * FROM ' . Schema::REFERENCE . " WHERE scope = :s AND status = 'aktiv' ORDER BY id DESC LIMIT 1",
                ['s' => $sc['scope']]);
            if ($refRow === null) {
                $res['status'] = 'keine_referenz';

                return $res;
            }
            $res['reference'] = $refRow + ['type' => 'approved'];
            if ((string)$refRow['version'] !== (string)$sc['version']) {
                $res['status'] = 'veraltet';
            }
            $ref = [];
            foreach ($db->all('SELECT path, hash FROM ' . Schema::REF_FILE . ' WHERE ref_id = :r', ['r' => (int)$refRow['id']]) as $r) {
                $ref[(string)$r['path']] = (string)$r['hash'];
            }
        }
        foreach ($ref as $path => $hash) {
            if (!isset($current[$path]) || $current[$path] === '') {
                $res['deleted'][] = $path;
            } elseif ($current[$path] !== $hash) {
                $res['changed'][] = $path;
            }
        }
        foreach ($current as $path => $hash) {
            if ($hash !== '' && !isset($ref[$path])) {
                if ($sc['scope'] === 'core' && $sc['algo'] === 'md5' && !preg_match('/\.(php\d?|phtml|phar|htaccess|user\.ini)$/i', $path)) {
                    continue;
                }
                $res['added'][] = $path;
            }
        }
        foreach (['added', 'deleted', 'changed'] as $k) {
            $res[$k . '_count'] = count($res[$k]);
            $res[$k]            = array_slice($res[$k], 0, self::MAX_LIST);
        }
        if ($res['status'] === 'ok' && ($res['added_count'] + $res['deleted_count'] + $res['changed_count']) > 0) {
            $res['status'] = 'abweichung';
        }

        return $res;
    }

    /**
     * @param array<string, mixed>|null $r
     * @return array<string, mixed>
     */
    private function coreResult(?array $r): array
    {
        if ($r === null) {
            return ['id' => 'integrity_core', 'applicable' => true, 'measured' => false, 'passed' => null, 'note' => 'Kein Core-Scan.', 'findings' => []];
        }
        $refNote = $r['algo'] === 'md5' ? 'Referenz: JTL-Prüfsummendatei ' . ($r['reference']['file'] ?? '') : 'Referenz: vom Admin bestätigter Stand';
        if (in_array($r['status'], ['keine_referenz', 'veraltet'], true)) {
            return ['id' => 'integrity_core', 'applicable' => true, 'measured' => false, 'passed' => null,
                'note' => 'Keine JTL-Prüfsummendatei für ' . $this->env->shopVersion . ' und ' . ($r['status'] === 'veraltet'
                    ? 'Referenz veraltet – nach Update neu bestätigen.' : 'keine bestätigte Referenz.'),
                'findings' => [$this->refFinding('integrity_core', $r)]];
        }
        $findings = [];
        if ($r['status'] === 'referenz_manipuliert') {
            $findings[] = FindingStore::make('integrity:core:csv', 'integrity_core', 'kritisch', 'JTL-Prüfsummendatei',
                'JTL-Prüfsummendatei mit dem offiziellen JTL-Shop-' . $this->env->shopVersion . '-Paket vergleichen.',
                'Die Datei ' . $r['reference']['file'] . ' hat sich seit der ersten Prüfung geändert, obwohl die Shop-Version gleich ist.',
                'Ein Angreifer könnte die Prüfsummen angepasst haben, um veränderte Dateien zu verbergen.',
                '„Erneut prüfen“ nach Austausch der Datei aus dem offiziellen Paket.', ['owner' => 'Shop-Administrator']);
        }
        if ($r['changed_count'] + $r['deleted_count'] + $r['added_count'] > 0) {
            $findings[] = $this->diffFinding('integrity_core', $r, $r['added_count'] > 0 ? 'kritisch' : 'hoch');
        }

        return ['id' => 'integrity_core', 'applicable' => true, 'measured' => true, 'passed' => $findings === [],
            'note' => $refNote . '. ' . $r['files'] . ' Dateien, ' . $r['changed_count'] . ' geändert, ' . $r['deleted_count'] . ' fehlend, '
                . $r['added_count'] . ' zusätzliche PHP-Dateien.', 'findings' => $findings];
    }

    /**
     * @param array<int, array<string, mixed>> $list
     * @return array<string, mixed>
     */
    private function extResult(array $list): array
    {
        if ($list === []) {
            return ['id' => 'integrity_ext', 'applicable' => false, 'measured' => false, 'passed' => null, 'note' => 'Keine Plugins/Templates.', 'findings' => []];
        }
        $findings = [];
        $noRef    = [];
        foreach ($list as $r) {
            if ($r['status'] === 'keine_referenz') {
                $noRef[] = $r['label'];
                continue;
            }
            if ($r['status'] === 'veraltet') {
                $findings[] = $this->refFinding('integrity_ext', $r);
            }
            if (($r['changed_count'] ?? 0) + ($r['deleted_count'] ?? 0) + ($r['added_count'] ?? 0) > 0 && $r['status'] !== 'veraltet') {
                $findings[] = $this->diffFinding('integrity_ext', $r, ($r['added_count'] ?? 0) > 0 ? 'hoch' : 'mittel');
            }
        }
        if ($noRef !== []) {
            $findings[] = FindingStore::make('integrity:ext:noref', 'integrity_ext', 'mittel', count($noRef) . ' Plugins/Templates',
                'Dateistand von ' . count($noRef) . ' Plugins/Templates prüfen und als Referenz bestätigen (Reiter „Integrität“).',
                'Ohne bestätigte Referenz: ' . implode(', ', array_slice($noRef, 0, 15)) . (count($noRef) > 15 ? ' …' : ''),
                'Der erste Scan wird nicht automatisch als vertrauenswürdig übernommen – sonst würde bereits eingeschleuster Code als „sauber“ gelten.',
                'Nach Bestätigung „Erneut prüfen“: Bereich muss „Referenz aktiv“ zeigen.', ['owner' => 'Shop-Administrator']);
        }
        $broken   = array_filter($findings, static fn(array $f): bool => $f['key'] !== 'integrity:ext:noref' && !str_starts_with($f['key'], 'integrity:ref:'));
        $measured = $noRef === [] && !array_filter($list, static fn(array $r): bool => $r['status'] === 'veraltet');

        return ['id' => 'integrity_ext', 'applicable' => true, 'measured' => $measured, 'passed' => $measured ? $broken === [] : null,
            'note' => count($list) . ' Bereiche, ' . count($noRef) . ' ohne Referenz, ' . count($broken) . ' mit Abweichungen.', 'findings' => $findings];
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function diffFinding(string $check, array $r, string $sev): array
    {
        $ex = array_merge(
            array_map(static fn($p) => '+ ' . $p, array_slice($r['added'], 0, 5)),
            array_map(static fn($p) => '~ ' . $p, array_slice($r['changed'], 0, 5)),
            array_map(static fn($p) => '− ' . $p, array_slice($r['deleted'], 0, 5))
        );

        return FindingStore::make(
            'integrity:diff:' . $r['scope'],
            $check,
            $sev,
            $r['label'],
            'Abweichende Dateien in ' . $r['label'] . ' prüfen (Reiter „Integrität“).',
            $r['added_count'] . ' hinzugefügt, ' . $r['changed_count'] . ' geändert, ' . $r['deleted_count'] . ' gelöscht. Beispiele: ' . implode(' | ', $ex),
            'Unerwartete Dateiänderungen sind ein typisches Zeichen für eingeschleusten Schadcode (z. B. Skimmer, Webshell).',
            'Dateien mit dem Originalpaket vergleichen. War die Änderung geplant: neue Referenz bestätigen. Danach „Erneut prüfen“.',
            ['owner' => $r['scope'] === 'core' ? 'Shop-Administrator' : 'Entwickler/Agentur']
        );
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function refFinding(string $check, array $r): array
    {
        $old = $r['reference']['version'] ?? '';

        return FindingStore::make(
            'integrity:ref:' . $r['scope'],
            $check,
            'mittel',
            $r['label'],
            $r['status'] === 'veraltet'
                ? 'Nach Update von ' . $r['label'] . ' (' . $old . ' → ' . $r['version'] . ') neue Referenz bestätigen.'
                : 'Referenz für ' . $r['label'] . ' prüfen und bestätigen.',
            $r['status'] === 'veraltet' ? 'Bestätigte Referenz gilt für Version ' . $old . ', installiert ist ' . $r['version'] . '.' : 'Keine bestätigte Referenz.',
            'Ohne gültige Referenz können geänderte Dateien nicht von geplanten Updates unterschieden werden.',
            'Reiter „Integrität“: Abweichungen prüfen, Referenz mit Begründung bestätigen, „Erneut prüfen“.',
            ['owner' => 'Shop-Administrator']
        );
    }

    /**
     * Approves the scope's files of the last completed run as new reference.
     */
    public function approve(string $scope, string $reason, string $actor, int $now): ?string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            return 'Bitte eine Begründung (mind. 5 Zeichen) angeben.';
        }
        $run = $this->lastDone();
        if ($run === null) {
            return 'Noch kein abgeschlossener Scan.';
        }
        $runId = (int)$run['id'];
        $sc    = null;
        foreach (json_decode((string)$run['cursor'], true)['scopes'] ?? [] as $s) {
            if ($s['scope'] === $scope) {
                $sc = $s;
            }
        }
        if ($sc === null || ($scope === 'core' && $sc['algo'] === 'md5')) {
            return 'Bereich nicht gefunden oder durch JTL-Prüfsummen abgedeckt.';
        }
        $db = $this->store->db();
        $tx = $db->begin();
        try {
            $db->exec('UPDATE ' . Schema::REFERENCE . " SET status = 'abgeloest' WHERE scope = :s AND status = 'aktiv'", ['s' => $scope]);
            $refId = $db->insert(Schema::REFERENCE, [
                'scope'       => $scope,
                'version'     => (string)$sc['version'],
                'status'      => 'aktiv',
                'approved_by' => $actor,
                'approved_at' => T::fmt($now),
                'reason'      => mb_substr($reason, 0, 2000),
                'run_id'      => $runId,
                'file_count'  => 0,
            ]);
            $n = $db->exec(
                'INSERT INTO ' . Schema::REF_FILE . ' (ref_id, path, hash) SELECT :ref, path, hash FROM ' . Schema::SCAN_FILE
                    . " WHERE run_id = :r AND scope = :s AND hash <> ''",
                ['ref' => $refId, 'r' => $runId, 's' => $scope]
            );
            $db->update(Schema::REFERENCE, ['file_count' => $n], ['id' => $refId]);
            $db->commit($tx);
        } catch (\Throwable $e) {
            $db->rollBack($tx);

            return 'Fehler: ' . $e->getMessage();
        }
        $this->store->audit($now, $actor, 'reference_approved', $scope, 'Version ' . $sc['version'] . ', ' . $n . ' Dateien, Lauf #' . $runId . ' | ' . $reason);

        return null;
    }
}
