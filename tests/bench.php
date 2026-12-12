<?php

declare(strict_types=1);

/*
 * Measures what the README reports: php tests/bench.php [commands]
 *   - cold load: a fresh PHP process loads the library and builds a client (no connection)
 *   - one session against the fake registry on 127.0.0.1: connect + login, then N domain checks
 * Offline only.
 */

require __DIR__ . '/bootstrap.php';

use AllsWeb\NixiEpp\Tests\Support\Certs;
use AllsWeb\NixiEpp\Tests\Support\Registry;

$commands = (int) ($argv[1] ?? 1000);

/** @param list<float> $xs */
function pct(array $xs, float $p): float
{
    sort($xs);
    return $xs[(int) min(count($xs) - 1, max(0, ceil($p * count($xs)) - 1))];
}

// Cold load, 20 fresh processes.
$src = dirname(__DIR__) . '/src/';
$code = '$t = hrtime(true);'
    . 'spl_autoload_register(function ($c) { if (str_starts_with($c, "AllsWeb\\\\NixiEpp\\\\")) require ' . var_export($src, true) . ' . str_replace("\\\\", "/", substr($c, 16)) . ".php"; });'
    . '$c = new AllsWeb\NixiEpp\NixiEppClient(["environment" => "ote", "clientId" => "example_in", "password" => "Secret-Pass1", "certificate" => "c.pem", "privateKey" => "k.pem"]);'
    . 'echo (hrtime(true) - $t) / 1e6;';
$cold = [];
for ($i = 0; $i < 20; $i++) {
    $cold[] = (float) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -d extension_dir=' . escapeshellarg((string) ini_get('extension_dir')) . ' -r ' . escapeshellarg($code) . ' 2>/dev/null');
}
$cold = array_values(array_filter($cold, static fn (float $x): bool => $x > 0));
if ($cold === []) {
    // php -n may lack the extensions on this system: measure with the normal ini instead.
    for ($i = 0; $i < 20; $i++) {
        $cold[] = (float) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code));
    }
}
$files = count(glob($src . '{,*/}*.php', GLOB_BRACE) ?: []);

$reg = new Registry();
$client = $reg->client();
$t = hrtime(true);
$client->connect();
$connectMs = (hrtime(true) - $t) / 1e6;
$lat = [];
$start = hrtime(true);
for ($i = 0; $i < $commands; $i++) {
    $t = hrtime(true);
    $client->domain->check(["bench-$i-example.in"]);
    $lat[] = (hrtime(true) - $t) / 1e6;
}
$totalMs = (hrtime(true) - $start) / 1e6;
$client->close();
$logins = count(array_filter($reg->commands(), static fn (string $c): bool => $c === 'login'));

printf("PHP %s, OpenSSL %s\n", PHP_VERSION, OPENSSL_VERSION_TEXT);
printf("cold load + new client (fresh process): median %.2f ms, p95 %.2f ms (%d source files)\n", pct($cold, 0.5), pct($cold, 0.95), $files);
printf("connect (TCP + TLS 1.3 + greeting + login) to the fake registry: %.1f ms\n", $connectMs);
printf("%d domain:check commands in one session: median %.3f ms, p95 %.3f ms, total %.0f ms (%.0f commands/s), logins: %d\n",
    $commands, pct($lat, 0.5), pct($lat, 0.95), $totalMs, $commands / ($totalMs / 1000), $logins);
printf("peak memory: %.1f MB\n", memory_get_peak_usage(true) / 1048576);
unset($reg);
Certs::dir();
