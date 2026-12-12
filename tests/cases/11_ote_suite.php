<?php

declare(strict_types=1);

use AllsWeb\NixiEpp\Tests\Support\Certs;
use AllsWeb\NixiEpp\Tests\Support\Files;
use AllsWeb\NixiEpp\Tests\Support\Registry;

// The OT&E live suite (tests/ote/run.php) itself, run offline against the fake registry: it must
// refuse production, pass every scenario on a registry that answers like OT&E, and write a report
// and a transcript that hold no password.

/**
 * Runs the OT&E suite with these environment variables.
 *
 * @param array<string, string> $env
 * @return array{exit: int, out: string, err: string}
 */
function oteRun(array $env, int $timeout = 120): array
{
    $base = [];
    foreach (['PATH', 'SYSTEMROOT', 'TMPDIR', 'TEMP', 'TMP'] as $k) {
        if (getenv($k) !== false) {
            $base[$k] = (string) getenv($k);
        }
    }
    $p = proc_open([PHP_BINARY, dirname(__DIR__) . '/ote/run.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $base + $env);
    if (!is_resource($p)) {
        throw new RuntimeException('cannot start the OT&E suite');
    }
    fclose($pipes[0]);
    stream_set_timeout($pipes[1], $timeout);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['exit' => proc_close($p), 'out' => $out, 'err' => $err];
}

/** @return array<string, string> environment for both accounts of this fake registry */
function oteEnv(Registry $reg, string $out): array
{
    return [
        'NIXI_OTE_HOST' => '127.0.0.1',
        'NIXI_OTE_PORT' => (string) $reg->port,
        'NIXI_OTE_CA' => Certs::path('serverCa'),
        'NIXI_OTE_A_CLIENT_ID' => Certs::CLIENT_ID,
        'NIXI_OTE_A_PASSWORD' => Registry::PASSWORD,
        'NIXI_OTE_A_CERT' => Certs::path('client'),
        'NIXI_OTE_A_KEY' => Certs::path('clientKey'),
        'NIXI_OTE_B_CLIENT_ID' => Registry::CLIENT_ID_B,
        'NIXI_OTE_B_PASSWORD' => Registry::PASSWORD_B,
        'NIXI_OTE_B_CERT' => Certs::path('clientOtherCn'),
        'NIXI_OTE_B_KEY' => Certs::path('clientKey'),
        'NIXI_OTE_PREFIX' => 'TST',
        'NIXI_OTE_OUT' => $out,
        'NIXI_OTE_READ_TIMEOUT' => '10',
    ];
}

test('ote suite: refuses the production host, a host without an "ote" label, and a custom host without a CA', function () {
    $reg = registry();
    $out = Files::tempDir('ote-refuse');
    foreach (['epp.nixiregistry.in', 'EPP.NIXIREGISTRY.IN', 'epp.example.in', '203.0.113.10'] as $host) {
        $r = oteRun(['NIXI_OTE_HOST' => $host] + oteEnv($reg, $out));
        eq(2, $r['exit'], "exit code for $host");
        contains('refusing to run against ' . strtolower($host), $r['err']);
        eq('', $r['out'], "nothing done for $host");
    }
    $env = oteEnv($reg, $out);
    unset($env['NIXI_OTE_CA']);
    $r = oteRun($env);
    eq(2, $r['exit']);
    contains('NIXI_OTE_CA is required', $r['err']);
    $env = oteEnv($reg, $out);
    unset($env['NIXI_OTE_B_PASSWORD']);
    $r = oteRun($env);
    eq(2, $r['exit']);
    contains('NIXI_OTE_B_PASSWORD', $r['err']);
    eq([], array_values(array_diff(scandir($out) ?: [], ['.', '..'])), 'no report for a refused run');
});

test('ote suite: every scenario passes against the fake registry, with a report and a masked transcript', function () {
    $reg = new Registry(['idle' => 1.5]);
    $out = Files::tempDir('ote-run');
    // Public addresses that nothing connects to (a root server operator's block): the registry refuses documentation addresses.
    $r = oteRun(oteEnv($reg, $out) + ['NIXI_OTE_ALLOW_PASSWORD_CHANGE' => '1', 'NIXI_OTE_IDLE_SECONDS' => '8', 'NIXI_OTE_GLUE_IPV4' => '198.41.0.4', 'NIXI_OTE_GLUE_IPV6' => '2001:503:ba3e::2:30']);
    eq(0, $r['exit'], "exit code; output:\n" . $r['out'] . $r['err']);
    $report = json_decode((string) file_get_contents("$out/report.json"), true);
    ok(is_array($report), 'report.json is JSON');
    eq(0, $report['summary']['failed'], 'failed steps');
    $ids = array_column($report['steps'], 'id');
    foreach (['S01.1', 'S02.6', 'S03.2', 'S04.4', 'S04.8', 'S04.9', 'S04.10', 'S05.4', 'S05.6', 'S06.11', 'S07.4', 'S08.12', 'S08.17', 'S09.A', 'S09.B', 'S10.8', 'S10.16', 'S11.4', 'S12.4', 'S13.1', 'S13.3', 'S13.4', 'S13.5', 'S14.4', 'S15.4', 'S16.1', 'clean.A', 'clean.B'] as $id) {
        ok(in_array($id, $ids, true), "step $id ran");
    }
    $byId = array_column($report['steps'], null, 'id');
    eq(2004, $byId['S13.1']['code'], 'an IDN table under .in is refused, as on OT&E');
    eq(1000, $byId['S13.3']['code'] ?? null, 'a label of Devanagari letters is accepted under .भारत');
    ok(isset($byId['S13.4']), 'S13.4: a Unicode label under .in without the idn extension is recorded');
    foreach ($report['created']['A']['domains'] as $d) {
        if (str_starts_with($d, 'xn--')) {
            $label = explode('.', AllsWeb\NixiEpp\Internal\Validate::unicode($d))[0];
            ok((bool) preg_match('/^[\x{0905}-\x{0939}\x{093E}-\x{094D}]+$/u', $label), "IDN label of Devanagari letters and signs only: $label");
        }
    }
    // As on OT&E: a renewed or restored domain stays in pendingDelete, so its contacts cannot go yet.
    ok($report['leftovers'] !== [], 'leftovers are listed');
    foreach ($report['leftovers'] as $l) {
        ok(str_contains($l, 'contact') && str_contains($l, 'EPP 2305'), "expected leftover: $l");
    }
    foreach ($report['steps'] as $s) {
        eq(['id', 'command', 'expected', 'code', 'msg', 'reason', 'kind', 'ms', 'pass', 'note'], array_keys($s), 'step fields');
    }
    $stale = array_values(array_filter($report['steps'], static fn (array $s): bool => $s['id'] === 'S07.3'))[0];
    eq(2004, $stale['code'], 'a renew with the old curExpDate is refused with 2004');
    ok(str_contains(json_encode($report['greeting']), 'secDNS-1.1'), 'the greeting is recorded');
    $transcript = (string) file_get_contents("$out/transcript.log");
    ok(substr_count($transcript, "\n") > 100, 'the transcript has every command');
    foreach ([$transcript, (string) file_get_contents("$out/report.json"), $r['out'], $r['err']] as $i => $text) {
        notContains(Registry::PASSWORD, $text, "password A in output $i");
        notContains(Registry::PASSWORD_B, $text, "password B in output $i");
    }
    contains('<pw>***</pw>', $transcript, 'passwords are masked in the transcript');
    contains('<domain:authInfo>***</domain:authInfo>', $transcript, 'auth codes are masked in the transcript');
    eq('', (string) file_get_contents("$out/password-recovery.txt"), 'the recovery file is emptied once the password is back');
    eq(0600, fileperms("$out/password-recovery.txt") & 0777, 'the recovery file is private');
    $c = $reg->client();
    $c->connect();
    ok($c->isConnected(), 'the original password works again');
    $c->close();
});

test('ote suite: NIXI_OTE_ONLY runs the named scenarios and their setup only', function () {
    $reg = registry();
    $out = Files::tempDir('ote-only');
    $r = oteRun(oteEnv($reg, $out) + ['NIXI_OTE_ONLY' => 's03,S05']);
    eq(0, $r['exit'], $r['out'] . $r['err']);
    $report = json_decode((string) file_get_contents("$out/report.json"), true);
    $ids = array_values(array_unique(array_map(static fn (array $s): string => explode('.', $s['id'])[0], $report['steps'])));
    eq(['setup', 'S03', 'S05', 'clean'], $ids);
    contains('NIXI_OTE_GLUE_IPV4', $r['out'], 'S05 says what it needs when no glue is given');
    eq([], $report['leftovers'], 'cleanup removed what the run created');
});
