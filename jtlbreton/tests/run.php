<?php

declare(strict_types=1);

/**
 * Usage: php tests/run.php [filter]
 * Runs every function named test_* from tests/*Test.php against in-memory SQLite.
 */

require __DIR__ . '/bootstrap.php';

$filter = $argv[1] ?? '';
$before = get_defined_functions()['user'];
foreach (glob(__DIR__ . '/*Test.php') ?: [] as $f) {
    require $f;
}
$tests  = array_values(array_filter(
    array_diff(get_defined_functions()['user'], $before),
    static fn(string $fn): bool => str_starts_with($fn, 'test_') && ($filter === '' || str_contains($fn, strtolower($filter)))
));
$pass   = 0;
$failed = [];
foreach ($tests as $fn) {
    try {
        $fn();
        ++$pass;
        echo "PASS  {$fn}\n";
    } catch (\Throwable $e) {
        $failed[] = $fn;
        echo "FAIL  {$fn}: " . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}
echo "\n" . $pass . ' bestanden, ' . count($failed) . ' fehlgeschlagen, ' . count($tests) . " gesamt\n";
exit($failed === [] ? 0 : 1);
