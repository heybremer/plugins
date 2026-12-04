<?php

declare(strict_types=1);

use Plugin\jtlbreton\src\Access;
use Plugin\jtlbreton\src\Advisories;
use Plugin\jtlbreton\src\Collectors;
use Plugin\jtlbreton\src\ExpectedJobs;
use Plugin\jtlbreton\src\RuleEngine;
use Plugin\jtlbreton\src\Schema;
use Plugin\jtlbreton\src\Settings;
use Plugin\jtlbreton\src\T;

/** Wednesday 10:00 – inside business hours. */
define('S_NOW', (int)strtotime('2026-12-02 10:00:00'));

function s_rules($s): array
{
    return (new RuleEngine($s->store, $s->events, $s->settings))->run();
}

function s_events($db, string $rule): array
{
    return $db->all('SELECT * FROM ' . Schema::EVENT . ' WHERE rule_id = :r ORDER BY id', ['r' => $rule]);
}

// 1 ─ Expected Wawi transfer stays silent, overruns alert again per window
function test_s1_erwarteter_wawi_transfer(): void
{
    $db   = test_db();
    $root = test_root();
    $env  = test_env($root);
    $s    = test_scanner($db, $env);
    $now  = strtotime('2026-12-02 10:00:00');
    eq(null, (new ExpectedJobs($db))->save([
        'name' => 'JTL-Wawi Abgleich', 'source' => 'wawi_dbes', 'scope' => 'orders', 'weekdays' => '1234567',
        'time_from' => '00:00', 'time_to' => '23:59', 'max_volume' => '200', 'window_minutes' => '60',
    ], 'admin', $now));
    for ($i = 0; $i < 100; $i++) {
        $db->insert('tbestellung', ['cAbgeholt' => 'N']);
    }
    $c = new Collectors($s->store, $env, $s->settings);
    $c->transfers($now);
    $db->exec("UPDATE tbestellung SET cAbgeholt = 'Y' WHERE kBestellung <= 50");
    $s->store->setSnapshot('wawi_heartbeat', T::fmt($now + 600), $now);
    $c->transfers($now + 900);
    eq([], s_rules($s), 'erwarteter Abruf darf keinen Verdachtsfall erzeugen');
    $obs = $db->one('SELECT * FROM ' . Schema::OBSERVATION . " WHERE kind = 'transfer'");
    eq('wawi_dbes', $obs['source']);
    eq(50, (int)$obs['volume']);

    for ($i = 0; $i < 300; $i++) {
        $db->insert('tbestellung', ['cAbgeholt' => 'Y']);
    }
    $s->store->setSnapshot('wawi_heartbeat', T::fmt($now + 1700), $now);
    $c->transfers($now + 1800);
    s_rules($s);
    $over = s_events($db, 'R09');
    eq(1, count($over), 'Überschreitung erkannt');
    eq(350, (int)$over[0]['record_count']);

    for ($i = 0; $i < 250; $i++) {
        $db->insert('tbestellung', ['cAbgeholt' => 'Y']);
    }
    $s->store->setSnapshot('wawi_heartbeat', T::fmt($now + 9000), $now);
    $c->transfers($now + 9100);
    s_rules($s);
    eq(2, count(s_events($db, 'R09')), 'erneute Überschreitung im nächsten Fenster → erneuter Alarm');
    rrmdir($root);
}

// 2 ─ Newly privileged account moves data in bulk
function test_s2_neu_berechtigtes_konto_massenexport(): void
{
    $db   = test_db();
    $root = test_root();
    $env  = test_env($root);
    $s    = test_scanner($db, $env);
    $db->insert('tadminlogin', ['cLogin' => 'chef', 'kAdminlogingruppe' => 1, 'bAktiv' => 1, 'b2FAauth' => 1]);
    $c = new Collectors($s->store, $env, $s->settings);
    $c->accounts(S_NOW);
    eq([], s_rules($s), 'Ausgangsstand erzeugt keine Fälle');

    $db->insert('tadminlogin', ['cLogin' => 'neuadmin', 'kAdminlogingruppe' => 1, 'bAktiv' => 1, 'b2FAauth' => 0]);
    $c->accounts(S_NOW + 600);
    $s->store->observe('export', S_NOW + 1200, 'neuadmin', '', 'exportformat', 'produkte', 5000, ['exportID' => 3]);
    $s->store->observe('export', S_NOW + 1300, 'chef', '', 'exportformat', 'produkte', 5000, ['exportID' => 3]);
    s_rules($s);
    $new = s_events($db, 'R05');
    eq(1, count($new));
    eq('kritisch', $new[0]['severity'], 'Konto in Administratorengruppe');
    $corr = s_events($db, 'R13');
    eq(1, count($corr), 'nur das neue Konto korreliert');
    eq('kritisch', $corr[0]['severity']);
    ok(str_contains($corr[0]['title'], 'neuadmin'));
    eq(5000, (int)$corr[0]['record_count']);

    $db->insert('tsynclogin', ['cName' => 'wawi', 'cPass' => 'x']);
    $c->api(S_NOW + 1400);
    $db->exec("UPDATE tsynclogin SET cName = 'wawi2'");
    $c->api(S_NOW + 1500);
    $s->store->observe('transfer', S_NOW + 1600, 'Wawi-Sync', '', 'wawi_dbes', 'customers', 800);
    s_rules($s);
    eq(1, count(s_events($db, 'R08')), 'geänderter Sync-Zugang');
    eq(2, count(s_events($db, 'R13')), 'Sync-Zugang geändert + Massenabruf');
    rrmdir($root);
}

// 3 ─ Missing / disabled log source
function test_s3_fehlende_protokollquelle(): void
{
    $db   = test_db();
    $root = test_root();
    $env  = test_env($root, []);
    $s    = test_scanner($db, $env);
    (new Collectors($s->store, $env, $s->settings))->authLog(S_NOW);
    $src = $db->one('SELECT * FROM ' . Schema::SOURCE . " WHERE source = 'auth_log'");
    eq('deaktiviert', $src['status']);
    eq(null, $src['coverage_from'], 'keine Abdeckung');
    $w = implode(' | ', array_column($s->warnings(S_NOW), 'text'));
    ok(str_contains($w, 'Protokollquelle gestört'), 'Warnung zur Quelle');
    $s->runChecks(S_NOW, ['auth_logging']);
    eq(0, (int)$db->val('SELECT passed FROM ' . Schema::CHECK . " WHERE check_id = 'auth_logging'"));

    $db2  = test_db();
    $env2 = test_env($root, ['db']);
    $s2   = test_scanner($db2, $env2);
    (new Collectors($s2->store, $env2, $s2->settings))->authLog(S_NOW);
    $src2 = $db2->one('SELECT * FROM ' . Schema::SOURCE . " WHERE source = 'auth_log'");
    eq('keine_daten', $src2['status'], 'Protokoll aktiv, aber leer');
    eq(null, $src2['coverage_from']);
    rrmdir($root);
}

function s_integrity_run($s, int $now): void
{
    $s->integrity->start($now);
    $guard = 0;
    while (!$s->integrity->step($now, microtime(true) + 5) && ++$guard < 50) {
    }
    $s->applyIntegrity($now);
}

// 4 ─ First file scan without reference is not trusted
function test_s4_erster_scan_ohne_referenz(): void
{
    $db   = test_db();
    $root = test_root();
    $env  = test_env($root);
    $s    = test_scanner($db, $env);
    $db->insert('tplugin', ['cPluginID' => 'demo', 'cName' => 'Demo', 'nVersion' => '100', 'cVerzeichnis' => 'demo', 'nStatus' => 2]);
    s_integrity_run($s, S_NOW);
    $chk = static fn(string $id) => $db->one('SELECT * FROM ' . Schema::CHECK . ' WHERE check_id = :c', ['c' => $id]);
    eq(1, (int)$chk('integrity_core')['measured'], 'Core gegen JTL-Prüfsummen gemessen');
    eq(1, (int)$chk('integrity_core')['passed']);
    eq(0, (int)$chk('integrity_ext')['measured'], 'erster Scan ohne Referenz → nicht gemessen');
    eq('offen', $db->val('SELECT status FROM ' . Schema::FINDING . " WHERE dedupe_key = 'integrity:ext:noref'"));
    eq(0, (int)$db->val('SELECT COUNT(*) FROM ' . Schema::REFERENCE), 'keine automatische Referenz');

    eq(null, $s->integrity->approve('plugin:demo', 'Mit Originalpaket verglichen', 'chef', S_NOW + 60));
    eq(null, $s->integrity->approve('template:NOVA', 'Mit Originalpaket verglichen', 'chef', S_NOW + 60));
    ok($s->integrity->approve('template:NOVA', 'x', 'chef', S_NOW) !== null, 'Begründung Pflicht');
    $s->applyIntegrity(S_NOW + 60);
    eq(1, (int)$chk('integrity_ext')['measured']);
    eq(1, (int)$chk('integrity_ext')['passed']);
    eq('behoben', $db->val('SELECT status FROM ' . Schema::FINDING . " WHERE dedupe_key = 'integrity:ext:noref'"));

    file_put_contents($root . 'plugins/demo/Bootstrap.php', "<?php eval(\$_POST['x']);\n");
    file_put_contents($root . 'plugins/demo/shell.php', "<?php system(\$_GET['c']);\n");
    file_put_contents($root . 'includes/evil.php', "<?php // injected\n");
    s_integrity_run($s, S_NOW + 120);
    eq(0, (int)$chk('integrity_ext')['passed'], 'Abweichung erkannt');
    $res = json_decode((string)$s->store->snapshot('integrity_result'), true);
    $demo = array_values(array_filter($res['scopes'], static fn($x) => $x['scope'] === 'plugin:demo'))[0];
    eq(['shell.php'], $demo['added']);
    eq(['Bootstrap.php'], $demo['changed']);
    eq(0, (int)$chk('integrity_core')['passed'], 'zusätzliche PHP-Datei im Core');
    eq('kritisch', $db->val('SELECT severity FROM ' . Schema::FINDING . " WHERE dedupe_key = 'integrity:diff:core'"));

    file_put_contents($root . 'plugins/demo/info.xml', "<jtlshopplugin><Version>1.1.0</Version></jtlshopplugin>");
    s_integrity_run($s, S_NOW + 180);
    eq(0, (int)$chk('integrity_ext')['measured'], 'nach Update: Referenz veraltet → neu bestätigen');
    eq('offen', $db->val('SELECT status FROM ' . Schema::FINDING . " WHERE dedupe_key = 'integrity:ref:plugin:demo'"));
    eq(2, (int)$db->val('SELECT COUNT(*) FROM ' . Schema::REFERENCE), 'Freigabeverlauf bleibt erhalten');
    rrmdir($root);
}

// 5 ─ Affected vs fixed package versions
function test_s5_betroffene_und_behobene_versionen(): void
{
    $osv = ['affected' => [['package' => ['name' => 'phpunit/phpunit', 'ecosystem' => 'Packagist'], 'ranges' => [['type' => 'ECOSYSTEM',
        'events' => [['introduced' => '4.8.19'], ['fixed' => '4.8.28'], ['introduced' => '5.0.0'], ['fixed' => '5.6.3']]]]]]];
    [$range, $fixed] = Advisories::rangesFor($osv, 'phpunit/phpunit', '5.6.2');
    eq('5.6.3', $fixed);
    ok(str_contains($range, '>= 5.0.0, < 5.6.3'), $range);
    eq(null, Advisories::rangesFor($osv, 'phpunit/phpunit', '5.6.3')[1], 'behobene Version');

    $db   = test_db();
    $root = test_root();
    $env  = test_env($root);
    file_put_contents($root . 'includes/composer.lock', json_encode(['packages' => [['name' => 'phpunit/phpunit', 'version' => '5.6.2']]]));
    mkdir($root . 'plugins/demo/vendor/composer', 0777, true);
    file_put_contents($root . 'plugins/demo/vendor/composer/installed.json', json_encode(['packages' => [['name' => 'phpunit/phpunit', 'version' => 'v5.6.3']]]));
    $calls   = [];
    $handler = static function (string $m, string $url, string $body) use (&$calls, $osv): ?array {
        $calls[] = $m . ' ' . $url;
        if (str_ends_with($url, '/querybatch')) {
            $q = json_decode($body, true)['queries'];

            return ['status' => 200, 'headers' => [], 'body' => json_encode(['results' => array_map(
                static fn($x) => $x['version'] === '5.6.2' ? ['vulns' => [['id' => 'GHSA-r7c9-c69m-rph8']]] : new stdClass(),
                $q
            )])];
        }
        if (str_contains($url, '/v1/vulns/')) {
            return ['status' => 200, 'headers' => [], 'body' => json_encode($osv + ['id' => 'GHSA-r7c9-c69m-rph8', 'summary' => 'Code Injection in PHPUnit',
                'aliases' => ['CVE-2017-9841'], 'published' => '2022-03-26T00:19:30Z', 'database_specific' => ['severity' => 'CRITICAL']])];
        }

        return null;
    };
    $s = test_scanner($db, $env, $handler);
    $s->runChecks(S_NOW, ['composer_vulns']);
    $f = $db->all('SELECT * FROM ' . Schema::FINDING . " WHERE check_id = 'composer_vulns'");
    eq(1, count($f), 'nur die betroffene Version');
    ok(str_contains($f[0]['component'], '5.6.2 (includes)'));
    eq('kritisch', $f[0]['severity']);
    $adv = json_decode($f[0]['advisory'], true);
    eq('5.6.3', $adv['fixed']);
    eq('5.6.2', $adv['current']);
    eq('2022-03-26', $adv['date']);
    eq('OSV.dev', $adv['source']);
    ok(str_starts_with($f[0]['action'], 'Bibliothek phpunit/phpunit in includes auf 5.6.3 aktualisieren'));
    foreach ($calls as $c) {
        ok(str_contains($c, 'https://api.osv.dev/'), 'nur feste Quelle: ' . $c);
    }

    $data = $root . 'data/';
    mkdir($data);
    copy(dirname(__DIR__) . '/data/php_eol.json', $data . 'php_eol.json');
    file_put_contents($data . 'advisories.json', json_encode(['updated' => '2026-12-01', 'entries' => [[
        'component' => 'jtl-shop', 'id' => 'TEST-2026-1', 'title' => 'Testlücke', 'severity' => 'hoch', 'source' => 'Testquelle',
        'url' => 'https://example.org/adv', 'published' => '2026-11-30', 'affected' => [['introduced' => '5.0.0', 'fixed' => '5.6.2']],
    ]]]));
    $s2 = test_scanner(test_db(), $env, null, $data);
    $s2->runChecks(S_NOW, ['jtl_advisory']);
    $row = $s2->db->one('SELECT * FROM ' . Schema::CHECK . " WHERE check_id = 'jtl_advisory'");
    eq(0, (int)$row['passed'], '5.6.1 betroffen');
    eq('JTL-Shop auf 5.6.2 aktualisieren.', $s2->db->val('SELECT action FROM ' . Schema::FINDING . " WHERE check_id = 'jtl_advisory'"));
    $env->shopVersion = '5.6.2';
    $s3 = test_scanner(test_db(), $env, null, $data);
    $s3->runChecks(S_NOW, ['jtl_advisory']);
    eq(1, (int)$s3->db->val('SELECT passed FROM ' . Schema::CHECK . " WHERE check_id = 'jtl_advisory'"), '5.6.2 behoben');
    $s4 = test_scanner(test_db(), $env);
    $s4->runChecks(S_NOW, ['jtl_advisory']);
    eq(0, (int)$s4->db->val('SELECT measured FROM ' . Schema::CHECK . " WHERE check_id = 'jtl_advisory'"), 'ohne Quelle: Unbekannt, nicht positiv');
    rrmdir($root);
}

// 6 ─ Unauthorized panel access and confirmation
function test_s6_unberechtigter_zugriff(): void
{
    $db  = test_db();
    $set = new Settings($db);
    ok(!(new Access(['logged' => false, 'login' => '', 'group' => 0, 'permissions' => []], 1, $set, 7))->canView(), 'nicht angemeldet');
    $other = new Access(['logged' => true, 'login' => 'lager', 'group' => 3, 'permissions' => ['ORDER_VIEW']], 1, $set, 7);
    ok(!$other->canView(), 'ohne Plugin-Recht');
    $viewer = new Access(['logged' => true, 'login' => 'support', 'group' => 3, 'permissions' => ['PLUGIN_DETAIL_VIEW_7']], 1, $set, 7);
    ok($viewer->canView(), 'mit Plugin-Recht');
    ok(!$viewer->canConfirm(), 'darf nicht bestätigen');
    $admin = new Access(['logged' => true, 'login' => 'chef', 'group' => 1, 'permissions' => []], 1, $set, 7);
    ok($admin->canConfirm());
    eq(null, $set->set('confirmers', 'support'));
    $viewer2 = new Access(['logged' => true, 'login' => 'support', 'group' => 3, 'permissions' => ['PLUGIN_DETAIL_VIEW_7']], 1, new Settings($db), 7);
    ok($viewer2->canConfirm(), 'freigegebener Login');

    $s  = test_scanner($db, test_env(sys_get_temp_dir() . '/'));
    $id = $s->events->raise(['rule' => 'R05', 'key' => 'R05:x', 'severity' => 'hoch', 'title' => 'T', 'source' => 'accounts', 'source_known' => true,
        'count' => 1, 'investigation' => 'i', 'label' => 'l', 'obs_id' => 1, 'ts' => S_NOW])['id'];
    eq('verdacht', $db->val('SELECT status FROM ' . Schema::EVENT . ' WHERE id = :i', ['i' => $id]), 'startet als Verdachtsfall');
    ok($s->events->setStatus($id, 'bestaetigt', 'Angriff nachgewiesen', 'support', false, S_NOW) !== null, 'ohne Recht abgelehnt');
    ok($s->events->setStatus($id, 'bestaetigt', '', 'chef', true, S_NOW) !== null, 'Begründung Pflicht');
    eq(null, $s->events->setStatus($id, 'bestaetigt', 'Angriff nachgewiesen', 'chef', true, S_NOW));
    eq('bestaetigt', $db->val('SELECT status FROM ' . Schema::EVENT . ' WHERE id = :i', ['i' => $id]));
    eq(1, (int)$db->val('SELECT COUNT(*) FROM ' . Schema::AUDIT . " WHERE action = 'event_status'"), 'Statuswechsel im Audit-Log');
}

// 7 ─ Interrupted scan resumes, no overlap
function test_s7_unterbrochener_scan(): void
{
    $db   = test_db();
    $root = test_root();
    for ($i = 0; $i < 70; $i++) {
        file_put_contents($root . 'plugins/demo/f' . $i . '.php', "<?php // $i\n");
    }
    $env = test_env($root);
    $s   = test_scanner($db, $env);
    $db->insert('tplugin', ['cPluginID' => 'demo', 'cName' => 'Demo', 'nVersion' => '100', 'cVerzeichnis' => 'demo', 'nStatus' => 2]);
    eq(null, $s->settings->set('batch_files', '20'));

    ok($s->acquire('worker-a', S_NOW), 'erster Lauf erhält Sperre');
    ok(!$s->acquire('worker-b', S_NOW + 30), 'keine Überlappung');
    $runId = $s->integrity->start(S_NOW);
    eq(false, $s->integrity->step(S_NOW, microtime(true) + 5, 4), 'abgebrochen nach 4 Schritten');
    $hashed = (int)$db->val('SELECT COUNT(*) FROM ' . Schema::SCAN_FILE . ' WHERE run_id = :r AND hash IS NOT NULL', ['r' => $runId]);
    ok($hashed > 0, 'teilweise verarbeitet');
    ok($s->acquire('worker-b', S_NOW + 700), 'verwaiste Sperre wird übernommen');

    $guard = 0;
    while (!$s->integrity->step(S_NOW + 700, microtime(true) + 5, 2) && ++$guard < 100) {
    }
    eq($runId, (int)$s->integrity->lastDone()['id'], 'derselbe Lauf wurde fortgesetzt');
    $dups = (int)$db->val('SELECT COUNT(*) FROM (SELECT scope, path, COUNT(*) c FROM ' . Schema::SCAN_FILE
        . ' WHERE run_id = :r GROUP BY scope, path HAVING c > 1) x', ['r' => $runId]);
    eq(0, $dups, 'keine doppelten Einträge');
    eq(0, (int)$db->val('SELECT COUNT(*) FROM ' . Schema::SCAN_FILE . ' WHERE run_id = :r AND hash IS NULL', ['r' => $runId]));
    $demo = (int)$db->val('SELECT COUNT(*) FROM ' . Schema::SCAN_FILE . " WHERE run_id = :r AND scope = 'plugin:demo'", ['r' => $runId]);
    eq(count($s->integrity->listFiles(['scope' => 'plugin:demo', 'base' => $root . 'plugins/demo/', 'algo' => 'sha256'])), $demo);
    rrmdir($root);
}

// 8 ─ Repeated identical event is deduplicated
function test_s8_wiederholtes_ereignis(): void
{
    $db   = test_db();
    $root = test_root();
    $env  = test_env($root);
    $s    = test_scanner($db, $env);
    $c    = new Collectors($s->store, $env, $s->settings);
    for ($i = 0; $i < 5; $i++) {
        $db->insert('tjtllog', ['nLevel' => 200, 'cKey' => 'auth', 'cLog' => 'invalid password for user chef@203.0.113.7',
            'dErstellt' => T::fmt(S_NOW + $i * 30)]);
    }
    $c->authLog(S_NOW + 200);
    s_rules($s);
    $ev = s_events($db, 'R01');
    eq(1, count($ev), 'Alarm bei 5 Fehlversuchen');
    eq(1, (int)$ev[0]['occurrences']);
    eq(T::fmt(S_NOW + 120), $ev[0]['first_seen']);

    $c->authLog(S_NOW + 300);
    s_rules($s);
    eq(1, (int)s_events($db, 'R01')[0]['occurrences'], 'ohne neue Daten keine Zählung');

    $db->insert('tjtllog', ['nLevel' => 200, 'cKey' => 'auth', 'cLog' => 'invalid password for user chef@203.0.113.7', 'dErstellt' => T::fmt(S_NOW + 400)]);
    $c->authLog(S_NOW + 450);
    s_rules($s);
    $ev = s_events($db, 'R01');
    eq(1, count($ev), 'gleicher Fall');
    eq(2, (int)$ev[0]['occurrences']);
    eq(T::fmt(S_NOW + 400), $ev[0]['last_seen']);
    eq(6, (int)$ev[0]['record_count']);
    eq(2, (int)$db->val('SELECT COUNT(*) FROM ' . Schema::TIMELINE . ' WHERE event_id = :e', ['e' => (int)$ev[0]['id']]), 'Zeitverlauf erweitert');

    $db->insert('tjtllog', ['nLevel' => 200, 'cKey' => 'auth', 'cLog' => 'user chef@198.51.100.9 successfully logged in', 'dErstellt' => T::fmt(S_NOW + 500)]);
    $c->authLog(S_NOW + 550);
    s_rules($s);
    $fts = s_events($db, 'R03');
    eq(1, count($fts), 'Erfolg nach Fehlversuchen');
    eq('kritisch', $fts[0]['severity']);
    ok(str_contains((string)$fts[0]['details'], 'IP gewechselt'));

    eq(null, $s->events->setStatus((int)$ev[0]['id'], 'fehlalarm', 'Mitarbeiter hatte Passwort vergessen', 'chef', true, S_NOW + 600));
    for ($i = 0; $i < 5; $i++) {
        $db->insert('tjtllog', ['nLevel' => 200, 'cKey' => 'auth', 'cLog' => 'invalid password for user chef@203.0.113.7',
            'dErstellt' => T::fmt(S_NOW + 7200 + $i)]);
    }
    $c->authLog(S_NOW + 7300);
    s_rules($s);
    eq(2, count(s_events($db, 'R01')), 'nach Fehlalarm neuer Fall');
    rrmdir($root);
}
