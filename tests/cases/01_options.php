<?php

declare(strict_types=1);

use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\NixiEppException;
use AllsWeb\NixiEpp\Tests\Support\Certs;

/** Valid options for a client that is never connected. @param array<string, mixed> $over @return array<string, mixed> */
function offlineOptions(array $over = []): array
{
    return array_merge([
        'environment' => 'ote',
        'clientId' => Certs::CLIENT_ID,
        'password' => 'Secret-Pass1',
        'certificate' => Certs::path('client'),
        'privateKey' => Certs::path('clientKey'),
    ], $over);
}

test('options: a valid client is built without opening anything', function () {
    $c = new NixiEppClient(offlineOptions(['host' => '127.0.0.1', 'port' => 1, 'caFile' => Certs::path('serverCa')]));
    eq(false, $c->isConnected());
    eq(null, $c->greeting());
});

test('options: a login password longer than 16 characters is refused with a clear message (no loginSec)', function () {
    $e = throwsKind(fn () => new NixiEppClient(offlineOptions(['password' => str_repeat('a', 17)])), NixiEppException::CONFIG, 'longer than 16');
    contains('Login Security extension (RFC 8807)', $e->getMessage());
    contains('does not offer', $e->getMessage());
    eq(false, $e->retryable);
    notContains(str_repeat('a', 17), $e->getMessage());
    new NixiEppClient(offlineOptions(['password' => str_repeat('a', 16)]));
});

test('options: the 16-character limit counts characters, not bytes', function () {
    new NixiEppClient(offlineOptions(['password' => str_repeat('é', 16)]));
    throwsKind(fn () => new NixiEppClient(offlineOptions(['password' => str_repeat('é', 17)])), NixiEppException::CONFIG, 'longer than 16');
});

test('options: a password under 6 characters, with control characters or edge spaces is refused', function () {
    foreach (['abc12', "abc\n12345", ' abcdef', 'abcdef ', 'abc  def'] as $pw) {
        throwsKind(fn () => new NixiEppClient(offlineOptions(['password' => $pw])), NixiEppException::CONFIG, 'password');
    }
});

test('options: unknown keys, wrong environment, clientId, port and timeouts are config errors', function () {
    throwsKind(fn () => new NixiEppClient(offlineOptions(['clientID' => 'x'])), NixiEppException::CONFIG, 'unknown option "clientID"');
    throwsKind(fn () => new NixiEppClient(offlineOptions(['environment' => 'test'])), NixiEppException::CONFIG, 'environment');
    throwsKind(fn () => new NixiEppClient(offlineOptions(['clientId' => 'ab'])), NixiEppException::CONFIG, 'clientId');
    throwsKind(fn () => new NixiEppClient(offlineOptions(['port' => 70000])), NixiEppException::CONFIG, 'port');
    throwsKind(fn () => new NixiEppClient(offlineOptions(['timeouts' => ['read' => 0]])), NixiEppException::CONFIG, 'timeouts.read');
    throwsKind(fn () => new NixiEppClient(offlineOptions(['timeouts' => ['write' => 3]])), NixiEppException::CONFIG, 'timeouts');
    throwsKind(fn () => new NixiEppClient(offlineOptions(['clTRIDPrefix' => 'has space'])), NixiEppException::CONFIG, 'clTRIDPrefix');
    throwsKind(fn () => new NixiEppClient(offlineOptions(['logger' => 'not a function at all'])), NixiEppException::CONFIG, 'logger');
    throwsKind(fn () => new NixiEppClient(offlineOptions(['certificate' => ''])), NixiEppException::CONFIG, 'certificate is required');
});

test('options: a host override without caFile never falls back to the bundled CA or to no verification', function () {
    $c = new NixiEppClient(offlineOptions(['host' => '127.0.0.1', 'port' => 1]));
    $e = throwsKind(fn () => $c->connect(), NixiEppException::CONFIG, 'host is overridden');
    contains('verification is never turned off', $e->getMessage());
    eq(false, $c->isConnected());
});

test('options: the client cannot be cloned or serialized, and var_dump / print_r hide the password', function () {
    $c = new NixiEppClient(offlineOptions());
    throwsClass(fn () => clone $c, LogicException::class, 'cannot be cloned');
    throwsClass(fn () => serialize($c), LogicException::class, 'cannot be serialized');
    ob_start();
    var_dump($c);
    $dump = (string) ob_get_clean();
    notContains('Secret-Pass1', $dump);
    notContains('Secret-Pass1', print_r($c, true));
});

test('options: no global state and no network at load time', function () {
    // Loading every class and building clients for two environments opens nothing and shares nothing.
    $a = new NixiEppClient(offlineOptions(['environment' => 'production']));
    $b = new NixiEppClient(offlineOptions(['environment' => 'ote', 'clientId' => 'other_in']));
    ok($a->domain !== $b->domain && $a->poll !== $b->poll, 'each client has its own command objects');
    eq(false, $a->isConnected() || $b->isConnected());
});
