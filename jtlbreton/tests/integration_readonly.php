<?php

declare(strict_types=1);

/**
 * Read-only check of collector/check queries against a real JTL database and file tree.
 * Plugin tables live in SQLite; JTL tables are only SELECTed. Usage:
 *   php tests/integration_readonly.php <shop-root>
 */

require __DIR__ . '/bootstrap.php';

use Plugin\jtlbreton\src\Collectors;
use Plugin\jtlbreton\src\Db;
use Plugin\jtlbreton\src\Env;
use Plugin\jtlbreton\src\Integrity;
use Plugin\jtlbreton\src\Inventory;
use Plugin\jtlbreton\src\Settings;
use Plugin\jtlbreton\src\Store;

$root = rtrim($argv[1] ?? '', '/\\') . '/';
$cfg  = (string)file_get_contents($root . 'includes/config.JTL-Shop.ini.php');
$get  = static fn(string $k): string => preg_match("/define\('" . $k . "',\s*'([^']*)'\)/", $cfg, $m) ? $m[1] : '';
[$host, $port] = array_pad(explode(':', $get('DB_HOST')), 2, '3306');
$mysql = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $get('DB_NAME') . ';charset=utf8mb4', $get('DB_USER'), $get('DB_PASS'));
$mysql->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$mysql->exec('SET SESSION TRANSACTION READ ONLY');
$jtl = new Db($mysql);

$version = preg_match("/APPLICATION_VERSION'?\s*[,=]\s*'([^']+)'/", (string)file_get_contents($root . 'includes/defines_inc.php'), $m) ? $m[1] : '?';
echo "JTL-Shop $version, PHP " . PHP_VERSION . "\n";

$queries = [
    'auth log'      => "SELECT COUNT(*) FROM tjtllog WHERE cKey = 'auth'",
    'auth min'      => "SELECT MIN(dErstellt) FROM tjtllog WHERE cKey = 'auth'",
    'admins'        => 'SELECT COUNT(*) FROM (SELECT kAdminlogin, cLogin, kAdminlogingruppe, bAktiv, b2FAauth, locked_at, dGueltigBis FROM tadminlogin) x',
    'rechte'        => 'SELECT COUNT(*) FROM (SELECT kAdminlogingruppe, cRecht FROM tadminrechtegruppe) x',
    'sessions'      => 'SELECT COUNT(*) FROM (SELECT a.id, a.userID, a.updated, l.cLogin FROM active_admin_sessions a LEFT JOIN tadminlogin l ON l.kAdminlogin = a.userID) x',
    'orders Y'      => "SELECT COUNT(*) FROM tbestellung WHERE cAbgeholt = 'Y'",
    'customers Y'   => "SELECT COUNT(*) FROM tkunde WHERE cAbgeholt = 'Y'",
    'api_keys'      => 'SELECT COUNT(*) FROM (SELECT id FROM api_keys) x',
    'tsynclogin'    => 'SELECT COUNT(*) FROM (SELECT cName FROM tsynclogin) x',
    'ohne 2FA'      => 'SELECT COUNT(*) FROM tadminlogin WHERE bAktiv = 1 AND (b2FAauth = 0 OR b2FAauth IS NULL)',
    'logger mode'   => "SELECT GROUP_CONCAT(cWert) FROM teinstellungen WHERE cName = 'admin_login_logger_mode'",
    'cron table'    => 'SELECT COUNT(*) FROM (SELECT cronID, jobType, frequency, startDate, startTime, nextStart FROM tcron) x',
];
$fail = 0;
foreach ($queries as $label => $sql) {
    try {
        printf("  OK   %-12s %s\n", $label, var_export($jtl->val($sql), true));
    } catch (\Throwable $e) {
        ++$fail;
        printf("  FAIL %-12s %s\n", $label, $e->getMessage());
    }
}

$parsed = 0;
$rows   = $jtl->all("SELECT cLog FROM tjtllog WHERE cKey = 'auth' ORDER BY kLog DESC LIMIT 200");
foreach ($rows as $r) {
    $parsed += \Plugin\jtlbreton\src\AuthLogParser::parse((string)$r['cLog']) !== null ? 1 : 0;
}
echo '  auth log parsed: ' . $parsed . ' / ' . count($rows) . "\n";

$env = new Env($root, $version, PHP_VERSION, ['db'], $root . 'jtllogs/auth.log', 'http://127.0.0.1/WomosiWeb/');
$inv = new Inventory($jtl, $env);
echo '  plugins: ' . count($inv->plugins()) . ', templates: ' . count($inv->templates()) . ', composer locations: ' . count($inv->composer()) . "\n";
$sqlite = test_db();
$integ  = new Integrity(new Store($sqlite), $env, new Settings($sqlite), $inv);
echo '  core csv: ' . (is_file($integ->coreCsv()) ? 'vorhanden' : 'fehlt (' . basename($integ->coreCsv()) . ')') . "\n";
$t0 = microtime(true);
$n  = 0;
foreach ($integ->scopes() as $sc) {
    $n += count($integ->listFiles($sc));
}
printf("  integrity: %d Bereiche, %d Dateien gelistet in %.1fs\n", count($integ->scopes()), $n, microtime(true) - $t0);
echo $fail === 0 ? "Alle Abfragen OK\n" : "$fail Abfragen fehlgeschlagen\n";
exit($fail === 0 ? 0 : 1);
