<?php

declare(strict_types=1);

use Plugin\jtlbreton\src\AuthLogParser;
use Plugin\jtlbreton\src\ExpectedJobs;
use Plugin\jtlbreton\src\Notifier;
use Plugin\jtlbreton\src\Retention;
use Plugin\jtlbreton\src\Schema;
use Plugin\jtlbreton\src\Score;
use Plugin\jtlbreton\src\Store;
use Plugin\jtlbreton\src\T;

function test_u_authlog_formate(): void
{
    eq(['result' => 'ok', 'reason' => '', 'user' => 'chef', 'ip' => '203.0.113.7'], AuthLogParser::parse('user chef@203.0.113.7 successfully logged in'));
    eq('invalid_password', AuthLogParser::parse('invalid password for user a@b.de@2001:db8::1')['reason']);
    eq('a@b.de', AuthLogParser::parse('invalid password for user a@b.de@2001:db8::1')['user'], 'Login mit @');
    eq('user_not_found', AuthLogParser::parse('user x@1.2.3.4 not found')['reason']);
    eq('2fa_expired', AuthLogParser::parse('two factor authentication token for user x@1.2.3.4 expired')['reason']);
    eq(null, AuthLogParser::parse('irgendwas anderes'));
    $l = AuthLogParser::parseFileLine('[2026-12-02T10:00:00.000000+01:00] auth.INFO: user chef@1.2.3.4 successfully logged in [] []');
    eq('ok', $l['result']);
    eq('chef', $l['user']);
}

function test_u_score_nur_gemessene_kontrollen(): void
{
    $now  = (int)strtotime('2026-12-02 10:00:00');
    $rows = [];
    foreach (Score::CHECKS as $id => [$label, $w]) {
        $rows[] = ['check_id' => $id, 'applicable' => 1, 'measured' => 1, 'passed' => 1, 'measured_at' => T::fmt($now - 60), 'note' => ''];
    }
    $r = Score::compute($rows, $now, 48, 70);
    eq(100, $r['score']);
    eq(100, $r['coverage']);

    $rows[0]['passed'] = 0;
    $r = Score::compute($rows, $now, 48, 70);
    $total = array_sum(array_column(Score::CHECKS, 1));
    eq((int)round(($total - 15) * 100 / $total), $r['score']);
    eq(round(15 * 100 / $total, 1), $r['items'][0]['impact'], 'Einfluss sichtbar');

    foreach ($rows as $i => &$row) {
        if ($i > 2) {
            $row['measured'] = 0;
            $row['passed']   = null;
        }
    }
    unset($row);
    $r = Score::compute($rows, $now, 48, 70);
    eq(null, $r['score'], 'zu geringe Abdeckung → keine Bewertung');
    ok(!$r['sufficient']);

    $r = Score::compute([], $now, 48, 70);
    eq(null, $r['score'], 'fehlende Daten sind nie positiv');
    eq(0, $r['coverage']);

    $stale = array_map(static fn($x) => ['measured_at' => T::fmt($now - 49 * 3600)] + $x, array_map(static fn($x) => array_diff_key($x, ['measured_at' => 1]), $rows));
    $r     = Score::compute($stale, $now, 48, 70);
    eq(0, $r['measured_weight'], 'veraltete Ergebnisse zählen nicht');
    ok($r['items'][0]['stale']);

    $na                  = $rows;
    $na[0]['applicable'] = 0;
    $r = Score::compute($na, $now, 48, 1);
    eq($total - 15, $r['applicable_weight'], 'nicht anwendbar zählt nicht');
}

function test_u_zeitfenster_und_jobs(): void
{
    $t = (int)strtotime('2026-12-02 23:30:00');
    ok(T::inWindow($t, '22:00', '02:00'), 'über Mitternacht');
    ok(!T::inWindow($t, '06:00', '22:00'));
    $jobs = [['id' => 1, 'name' => 'Nacht', 'source' => 'wawi_dbes', 'scope' => '*', 'weekdays' => '3', 'time_from' => '22:00',
        'time_to' => '02:00', 'max_volume' => 100, 'window_minutes' => 60]];
    eq('erwartet', ExpectedJobs::evaluate($jobs, 'wawi_dbes', 'orders', $t, static fn() => 80)['status']);
    eq('volumen_ueberschritten', ExpectedJobs::evaluate($jobs, 'wawi_dbes', 'orders', $t, static fn() => 101)['status']);
    eq('zeit_ausserhalb', ExpectedJobs::evaluate($jobs, 'wawi_dbes', 'orders', $t + 86400, static fn() => 1)['status'], 'Donnerstag');
    eq('kein_job', ExpectedJobs::evaluate($jobs, 'erp', 'orders', $t, static fn() => 1)['status']);
    $db = test_db();
    ok((new ExpectedJobs($db))->save(['name' => 'x', 'source' => 'boese', 'scope' => 'orders', 'weekdays' => '1', 'time_from' => '00:00',
        'time_to' => '01:00', 'max_volume' => '1', 'window_minutes' => '60'], 'a', $t) !== null, 'Quelle validiert');
}

function test_u_unbekannte_quelle_bei_abruf_ohne_wawi(): void
{
    $db   = test_db();
    $root = test_root();
    $env  = test_env($root);
    $s    = test_scanner($db, $env);
    $now  = (int)strtotime('2026-12-02 10:00:00');
    $db->insert('tkunde', ['cAbgeholt' => 'N']);
    $c = new \Plugin\jtlbreton\src\Collectors($s->store, $env, $s->settings);
    $c->transfers($now);
    for ($i = 0; $i < 30; $i++) {
        $db->insert('tkunde', ['cAbgeholt' => 'Y']);
    }
    $c->transfers($now + 3600);
    (new \Plugin\jtlbreton\src\RuleEngine($s->store, $s->events, $s->settings))->run();
    $ev = $db->one('SELECT * FROM ' . Schema::EVENT . " WHERE rule_id = 'R12'");
    ok($ev !== null, 'Abruf ohne Wawi-Abgleich');
    eq(0, (int)$ev['source_known']);
    ok(str_contains((string)$ev['investigation'], 'Quelle unbekannt'), 'im Fall vermerkt');
    rrmdir($root);
}

function test_u_webroot_nur_bei_beobachteter_antwort(): void
{
    $db   = test_db();
    $root = test_root();
    file_put_contents($root . 'backup.sql', 'x');
    file_put_contents($root . 'alt.zip', 'x');
    $env = test_env($root);
    $s   = test_scanner($db, $env, static function (string $m, string $url): ?array {
        return ['status' => str_ends_with($url, 'backup.sql') ? 200 : 404, 'headers' => [], 'body' => ''];
    });
    $s->runChecks((int)strtotime('2026-12-02 10:00:00'), ['webroot_files']);
    $f = $db->all('SELECT * FROM ' . Schema::FINDING . " WHERE check_id = 'webroot_files'");
    eq(1, count($f), 'nur die öffentlich erreichbare Datei');
    eq('webroot:backup.sql', $f[0]['dedupe_key']);
    eq('kritisch', $f[0]['severity']);

    $db2 = test_db();
    $s2  = test_scanner($db2, $env, static fn(): ?array => null);
    $s2->runChecks((int)strtotime('2026-12-02 10:00:00'), ['webroot_files']);
    eq(0, (int)$db2->val('SELECT measured FROM ' . Schema::CHECK . " WHERE check_id = 'webroot_files'"), 'ohne Antwort nicht gemessen');
    eq(0, (int)$db2->val('SELECT COUNT(*) FROM ' . Schema::FINDING), 'keine Annahme „öffentlich“');
    rrmdir($root);
}

function test_u_header_cookie_https(): void
{
    $db   = test_db();
    $root = test_root();
    $env  = test_env($root);
    $s    = test_scanner($db, $env, static function (string $m, string $url): ?array {
        if (str_starts_with($url, 'http://')) {
            return ['status' => 301, 'headers' => ['location' => ['https://shop.test/']], 'body' => ''];
        }

        return ['status' => 200, 'headers' => [
            'set-cookie'             => ['JTLSHOP=abc; path=/; secure; HttpOnly'],
            'x-content-type-options' => ['nosniff'],
            'x-frame-options'        => ['SAMEORIGIN'],
        ], 'body' => ''];
    });
    $now = (int)strtotime('2026-12-02 10:00:00');
    $s->runChecks($now, ['cookie_flags', 'sec_headers', 'https']);
    eq(1, (int)$db->val('SELECT passed FROM ' . Schema::CHECK . " WHERE check_id = 'https'"));
    eq(0, (int)$db->val('SELECT passed FROM ' . Schema::CHECK . " WHERE check_id = 'cookie_flags'"), 'SameSite fehlt');
    ok(str_contains((string)$db->val('SELECT evidence FROM ' . Schema::FINDING . " WHERE check_id = 'cookie_flags'"), 'SameSite'));
    $missing = array_column($db->all('SELECT dedupe_key FROM ' . Schema::FINDING . " WHERE check_id = 'sec_headers' ORDER BY dedupe_key"), 'dedupe_key');
    eq(['header:Referrer-Policy', 'header:Strict-Transport-Security'], $missing);
    rrmdir($root);
}

function test_u_finding_dedupe_und_auto_behoben(): void
{
    $db   = test_db();
    $root = test_root();
    $env  = test_env($root);
    $env->constants['DEBUG_LEVEL'] = 1;
    $s   = test_scanner($db, $env);
    $now = (int)strtotime('2026-12-02 10:00:00');
    $s->runChecks($now, ['debug']);
    $s->runChecks($now + 60, ['debug']);
    $f = $db->all('SELECT * FROM ' . Schema::FINDING);
    eq(1, count($f), 'dedupliziert');
    eq(T::fmt($now), $f[0]['first_seen']);
    eq(T::fmt($now + 60), $f[0]['last_seen']);
    eq(null, $s->findings->falsePositive((int)$f[0]['id'], 'Testsystem', 'chef', $now));
    $s->runChecks($now + 120, ['debug']);
    eq('fehlalarm', $db->val('SELECT status FROM ' . Schema::FINDING), 'Fehlalarm bleibt bestehen');
    $s->findings->reopen((int)$f[0]['id'], 'chef', $now);
    $env->constants['DEBUG_LEVEL'] = 0;
    $s->runChecks($now + 180, ['debug']);
    eq('behoben', $db->val('SELECT status FROM ' . Schema::FINDING), 'bei erneuter Prüfung behoben');
    ok((int)$db->val('SELECT COUNT(*) FROM ' . Schema::AUDIT . " WHERE action IN ('finding_false_positive', 'finding_reopen', 'finding_resolved')") === 3);
    rrmdir($root);
}

function test_u_mail_ratenlimit_und_inhalt(): void
{
    $db   = test_db();
    $s    = test_scanner($db, test_env(sys_get_temp_dir() . '/'));
    $now  = (int)strtotime('2026-12-02 10:00:00');
    $sent = [];
    Notifier::$sender = static function (string $to, string $subj, string $body) use (&$sent): bool {
        $sent[] = $body;

        return true;
    };
    $s->settings->set('mail_enabled', '1');
    $s->settings->set('mail_to', 'sicherheit@example.org');
    $mk = static fn(string $k, int $obs) => $s->events->raise(['rule' => 'R03', 'key' => $k, 'severity' => 'kritisch', 'title' => 'Login nach Fehlversuchen',
        'source' => 'auth_log', 'source_known' => true, 'count' => 5, 'investigation' => 'x', 'label' => 'l', 'obs_id' => $obs, 'ts' => $now,
        'details' => ['IP' => '203.0.113.7']]);
    $mk('a', 1);
    $n = new Notifier($s->store, new \Plugin\jtlbreton\src\Settings($db));
    ok($n->notify([], $now));
    $mk('b', 2);
    ok(!$n->notify([], $now + 60), 'Ratenlimit');
    ok($n->notify([], $now + 3700), 'nach Ablauf');
    eq(2, count($sent));
    ok(!str_contains($sent[0], '203.0.113.7'), 'nur Kurzfassung, keine Details');
    Notifier::$sender = null;
}

function test_u_aufbewahrung(): void
{
    $db    = test_db();
    $store = new Store($db);
    $now   = (int)strtotime('2026-12-02 10:00:00');
    $store->observe('login_ok', $now - 100 * 86400, 'alt');
    $store->observe('login_ok', $now - 86400, 'neu');
    $db->insert(Schema::EVENT, ['dedupe_key' => 'x', 'status' => 'geschlossen', 'severity' => 'hoch', 'last_seen' => T::fmt($now - 400 * 86400)]);
    $db->insert(Schema::EVENT, ['dedupe_key' => 'y', 'status' => 'verdacht', 'severity' => 'hoch', 'last_seen' => T::fmt($now - 400 * 86400)]);
    $r = (new Retention($store, new \Plugin\jtlbreton\src\Settings($db)))->run($now);
    eq(1, $r['beobachtungen']);
    eq(1, $r['verdachtsfaelle'], 'offene Fälle bleiben');
    eq('neu', $db->val('SELECT actor FROM ' . Schema::OBSERVATION));
}

function test_u_keine_sensiblen_felder(): void
{
    $cols = [];
    foreach (Schema::tables() as $t => $def) {
        foreach (array_keys($def['cols']) as $c) {
            $cols[] = $c;
        }
    }
    foreach (['password', 'cPass', 'pass', 'token', 'session', 'sessionID', 'email', 'cMail', 'address', 'strasse', 'body'] as $bad) {
        ok(!in_array($bad, $cols, true), 'Spalte ' . $bad . ' darf nicht existieren');
    }
    $sql = implode("\n", Schema::createStatements('mysql'));
    ok(str_contains($sql, 'ENGINE=InnoDB'));
    ok(!str_contains(file_get_contents(dirname(__DIR__) . '/src/Collectors.php'), 'sessionID'), 'Sitzungs-ID wird nicht gelesen');
}

function test_u_ip_kuerzung(): void
{
    eq('203.0.113.0', Store::maskIp('203.0.113.77', 'gekuerzt'));
    eq('2001:db8:1::', Store::maskIp('2001:db8:1:2:3:4:5:6', 'gekuerzt'));
    eq('203.0.113.77', Store::maskIp('203.0.113.77', 'voll'));
}
