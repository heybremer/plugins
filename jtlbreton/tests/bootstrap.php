<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once dirname(__DIR__) . '/autoload.php';

use Plugin\jtlbreton\src\Db;
use Plugin\jtlbreton\src\Env;
use Plugin\jtlbreton\src\Http;
use Plugin\jtlbreton\src\Scanner;
use Plugin\jtlbreton\src\Schema;

final class TestFailure extends \RuntimeException
{
}

function ok(bool $cond, string $msg = 'Bedingung nicht erfüllt'): void
{
    if (!$cond) {
        throw new TestFailure($msg);
    }
}

function eq(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new TestFailure(($msg !== '' ? $msg . ': ' : '') . 'erwartet ' . var_export($expected, true) . ', erhalten ' . var_export($actual, true));
    }
}

/**
 * In-memory SQLite with plugin schema and the subset of JTL core tables the collectors read.
 */
function test_db(): Db
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db = new Db($pdo);
    Schema::install($db);
    foreach ([
        'CREATE TABLE tjtllog (kLog INTEGER PRIMARY KEY AUTOINCREMENT, nLevel INTEGER, cLog TEXT, cKey TEXT, kKey INTEGER, dErstellt TEXT)',
        'CREATE TABLE tadminlogin (kAdminlogin INTEGER PRIMARY KEY AUTOINCREMENT, cLogin TEXT, cPass TEXT, cName TEXT, cMail TEXT,
            kAdminlogingruppe INTEGER, nLoginVersuch INTEGER DEFAULT 0, dLetzterLogin TEXT, dGueltigBis TEXT, bAktiv INTEGER DEFAULT 1,
            b2FAauth INTEGER DEFAULT 0, locked_at TEXT)',
        'CREATE TABLE tadminrechtegruppe (cRecht TEXT, kAdminlogingruppe INTEGER)',
        'CREATE TABLE active_admin_sessions (id INTEGER PRIMARY KEY AUTOINCREMENT, updated TEXT, valid INTEGER, sessionID TEXT, userID INTEGER)',
        'CREATE TABLE tbestellung (kBestellung INTEGER PRIMARY KEY AUTOINCREMENT, cAbgeholt TEXT)',
        'CREATE TABLE tkunde (kKunde INTEGER PRIMARY KEY AUTOINCREMENT, cAbgeholt TEXT)',
        'CREATE TABLE api_keys (id INTEGER PRIMARY KEY AUTOINCREMENT, "key" TEXT, permissions INTEGER, created TEXT)',
        'CREATE TABLE tsynclogin (kSynclogin INTEGER PRIMARY KEY AUTOINCREMENT, cName TEXT, cPass TEXT)',
        'CREATE TABLE tplugin (kPlugin INTEGER PRIMARY KEY AUTOINCREMENT, cPluginID TEXT, cName TEXT, nVersion TEXT, cVerzeichnis TEXT, nStatus INTEGER)',
    ] as $sql) {
        $pdo->exec($sql);
    }

    return $db;
}

function test_root(): string
{
    $dir = sys_get_temp_dir() . '/jtlbreton_test_' . bin2hex(random_bytes(4)) . '/';
    mkdir($dir . 'plugins/demo', 0777, true);
    mkdir($dir . 'templates/NOVA', 0777, true);
    mkdir($dir . 'admin/includes/shopmd5files', 0777, true);
    mkdir($dir . 'includes', 0777, true);
    mkdir($dir . 'jtllogs', 0777, true);
    file_put_contents($dir . 'index.php', "<?php echo 'shop';\n");
    file_put_contents($dir . 'includes/globalinclude.php', "<?php // core\n");
    file_put_contents($dir . 'admin/index.php', "<?php // admin\n");
    file_put_contents($dir . 'plugins/demo/info.xml', "<jtlshopplugin><Version>1.0.0</Version></jtlshopplugin>");
    file_put_contents($dir . 'plugins/demo/Bootstrap.php', "<?php // demo\n");
    file_put_contents($dir . 'plugins/demo/frontend.js', "console.log(1);\n");
    file_put_contents($dir . 'templates/NOVA/template.xml', "<Template><Version>5.6.0</Version></Template>");
    file_put_contents($dir . 'templates/NOVA/index.tpl', "{block name='x'}{/block}\n");
    $csv = '';
    foreach (['index.php', 'includes/globalinclude.php', 'admin/index.php'] as $f) {
        $csv .= md5_file($dir . $f) . ';' . $f . "\n";
    }
    file_put_contents($dir . 'admin/includes/shopmd5files/5-6-1.csv', $csv);

    return $dir;
}

function test_env(string $root, array $loggerModes = ['db']): Env
{
    return new Env(
        $root,
        '5.6.1',
        '8.2.12',
        $loggerModes,
        $root . 'jtllogs/auth.log',
        'https://shop.test/',
        ['DEBUG_LEVEL' => 0, 'ini.display_errors' => '0'],
        ['global_cookie_secure' => 'Y', 'global_cookie_httponly' => 'Y', 'global_cookie_samesite' => 'Lax']
    );
}

/**
 * @param callable(string, string, string): ?array $handler
 */
function test_scanner(Db $db, Env $env, ?callable $handler = null, ?string $dataDir = null): Scanner
{
    $http          = new Http(['api.osv.dev', 'www.php.net']);
    $http->handler = $handler ?? static fn(): ?array => null;

    return new Scanner($db, $env, $dataDir ?? dirname(__DIR__) . '/data/', $http);
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) ? rrmdir($p) : unlink($p);
    }
    rmdir($dir);
}
