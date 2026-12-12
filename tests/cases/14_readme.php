<?php

declare(strict_types=1);

use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\Tests\Support\Registry;

// Every ```php block of README.md runs, against a fresh fake registry that holds what the README
// assumes your account has (FakeRegistry::seedReadme: example.in with its contacts and hosts, a
// domain of another registrar to transfer in, two outgoing transfers). A block that builds a client
// gets the fake registry's address, certificate and password; nothing ever reaches a real host.

/** @return list<array{line: int, code: string}> */
function readmeBlocks(): array
{
    $lines = file(dirname(__DIR__, 2) . '/README.md', FILE_IGNORE_NEW_LINES) ?: [];
    $out = [];
    $in = null;
    foreach ($lines as $i => $l) {
        if ($in === null && $l === '```php') {
            $in = ['line' => $i + 2, 'code' => ''];
        } elseif ($in !== null && $l === '```') {
            $out[] = $in;
            $in = null;
        } elseif ($in !== null) {
            $in['code'] .= $l . "\n";
        }
    }
    return $out;
}

/** @param array<string, mixed> $__opts */
function runReadmeBlock(string $__code, array $__opts, NixiEppClient $client): void
{
    ob_start();
    try {
        eval($__code);
    } finally {
        ob_end_clean();
    }
}

test('readme: every PHP example runs against the fake registry', function () {
    $blocks = readmeBlocks();
    ok(count($blocks) >= 12, 'the README has its examples');
    foreach ($blocks as $b) {
        $uses = ['use AllsWeb\\NixiEpp\\NixiEppClient;', 'use AllsWeb\\NixiEpp\\NixiEppException;'];
        $body = [];
        foreach (explode("\n", $b['code']) as $l) {
            if (preg_match('/^use [^;]+;$/', $l)) {
                $uses[] = $l;
            } elseif (!preg_match('/^(<\?php|require \'vendor\/autoload\.php\';)$/', $l)) {
                $body[] = $l;
            }
        }
        $code = implode("\n", array_unique($uses)) . "\n" . implode("\n", $body);
        // A client the block builds talks to the fake registry: its address, CA, certificate and
        // password win over the README's values.
        $code = str_replace(['new NixiEppClient([', 'NixiEppClient::checkCredentials(['], ['new NixiEppClient($__opts + [', 'NixiEppClient::checkCredentials($__opts + ['], $code);
        $reg = new Registry(['seed' => 'readme']);
        // The README's glue is documentation addresses: the test registry takes them (test-only option).
        $opts = $reg->options(['allowDocumentationAddresses' => true, 'logger' => static function (): void {
        }]);
        $client = new NixiEppClient($opts);
        $first = '';
        foreach ($body as $l) {
            if (trim($l) !== '' && !str_starts_with(trim($l), '//')) {
                $first = $l;
                break;
            }
        }
        // A block that starts by connecting gets a client that is not connected yet.
        if (!preg_match('/->connect\(\)|new NixiEppClient|NixiEppClient::/', $first)) {
            $client->connect();
        }
        try {
            runReadmeBlock($code, $opts, $client);
        } catch (Throwable $e) {
            throw new RuntimeException("README.md line {$b['line']}: " . get_class($e) . ': ' . $e->getMessage(), 0, $e);
        } finally {
            $client->close();
            $reg->stop();
        }
    }
});
