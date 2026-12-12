<?php

declare(strict_types=1);

/*
 * Runs the test suite: php tests/run.php [filter]
 * Offline only: the fake registry listens on 127.0.0.1, nothing else is ever contacted.
 */

require __DIR__ . '/bootstrap.php';

$filter = $argv[1] ?? '';
$files = glob(__DIR__ . '/cases/*.php') ?: [];
sort($files);
foreach ($files as $file) {
    require $file;
}

$passed = $failed = $skipped = 0;
$failures = [];
$started = microtime(true);
foreach ($GLOBALS['__tests'] as $name => $fn) {
    if ($filter !== '' && stripos($name, $filter) === false) {
        continue;
    }
    try {
        $fn();
        $passed++;
        echo '.';
    } catch (SkipTest $e) {
        $skipped++;
        echo 'S';
        $failures[] = "SKIP  $name: " . $e->getMessage();
    } catch (Throwable $e) {
        $failed++;
        echo 'F';
        $failures[] = "FAIL  $name\n      " . get_class($e) . ': ' . $e->getMessage() . "\n      at " . $e->getFile() . ':' . $e->getLine();
    }
    gc_collect_cycles();
}
echo "\n\n";
foreach ($failures as $f) {
    echo $f, "\n";
}
printf("\nPHP %s: %d passed, %d failed, %d skipped (%.1f s)\n", PHP_VERSION, $passed, $failed, $skipped, microtime(true) - $started);
exit($failed > 0 || ($passed === 0 && $skipped === 0) ? 1 : 0);
