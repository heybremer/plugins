<?php

declare(strict_types=1);

/**
 * Runs the plugin DDL in a throwaway MySQL database (created and dropped again). Usage:
 *   php tests/ddl_mysql.php <shop-root>
 */

require __DIR__ . '/bootstrap.php';

use Plugin\jtlbreton\src\Db;
use Plugin\jtlbreton\src\Schema;

$root = rtrim($argv[1] ?? '', '/\\') . '/';
$cfg  = (string)file_get_contents($root . 'includes/config.JTL-Shop.ini.php');
$get  = static fn(string $k): string => preg_match("/define\('" . $k . "',\s*'([^']*)'\)/", $cfg, $m) ? $m[1] : '';
[$host, $port] = array_pad(explode(':', $get('DB_HOST')), 2, '3306');
$pdo = new PDO('mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4', $get('DB_USER'), $get('DB_PASS'));
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
echo $pdo->query('SELECT VERSION()')->fetchColumn() . "\n";
$name = 'jtlbreton_ddltest';
$pdo->exec('DROP DATABASE IF EXISTS ' . $name);
$pdo->exec('CREATE DATABASE ' . $name . ' CHARACTER SET utf8mb4');
$pdo->exec('USE ' . $name);
$fail = 0;
foreach (Schema::createStatements('mysql') as $sql) {
    try {
        $pdo->exec($sql);
    } catch (\Throwable $e) {
        ++$fail;
        echo 'FAIL: ' . $e->getMessage() . "\n  " . substr($sql, 0, 160) . "\n";
    }
}
try {
    Schema::install(new Db($pdo));
    echo "install(): OK\n";
} catch (\Throwable $e) {
    ++$fail;
    echo 'install(): ' . $e->getMessage() . "\n";
}
$pdo->exec('DROP DATABASE ' . $name);
echo $fail === 0 ? "DDL OK\n" : "$fail Fehler\n";
exit($fail === 0 ? 0 : 1);
