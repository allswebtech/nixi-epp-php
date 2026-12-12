<?php

declare(strict_types=1);

use AllsWeb\NixiEpp\NixiEppException;

/** A connected client of the shared registry with a short read timeout. */
function quickClient(float $read = 1.0): AllsWeb\NixiEpp\NixiEppClient
{
    $c = registry()->client(['timeouts' => ['connect' => 5, 'read' => $read]]);
    $c->connect();
    return $c;
}

test('framing: an announced frame over 4 MiB is refused before its body is read', function () {
    $c = quickClient();
    registry()->steer([['on' => 'domain:check', 'do' => 'oversize']]);
    $e = throwsKind(fn () => $c->domain->check(['example.in']), NixiEppException::PROTOCOL, 'above the limit of 4194304');
    eq(true, $e->retryable);
    eq(false, $c->isConnected());
});

test('framing: a length that does not count its own header is a protocol error', function () {
    $c = quickClient();
    registry()->steer([['on' => 'domain:check', 'do' => 'bad_length']]);
    throwsKind(fn () => $c->domain->check(['example.in']), NixiEppException::PROTOCOL, 'impossible');
    eq(false, $c->isConnected());
});

test('framing: one deadline for the whole frame: a trickling answer times out', function () {
    $c = quickClient(0.6);
    registry()->steer([['on' => 'domain:check', 'do' => 'trickle', 'ms' => 40]]);
    $t = microtime(true);
    $e = throwsKind(fn () => $c->domain->check(['example.in']), NixiEppException::TIMEOUT);
    ok(microtime(true) - $t < 2.0, 'gave up near the deadline, not per byte');
    eq(true, $e->retryable);
    eq(false, $c->isConnected());
});

test('framing: a slow answer inside the deadline is read whole, across partial reads', function () {
    $c = quickClient(3.0);
    registry()->steer([['on' => 'domain:check', 'do' => 'trickle', 'ms' => 1]]);
    eq(true, $c->domain->check(['free-trickle-example.in'])->available('free-trickle-example.in'));
    registry()->steer([['on' => 'domain:check', 'do' => 'slow', 'ms' => 300]]);
    eq(true, $c->domain->check(['free-slow-example.in'])->available('free-slow-example.in'));
    ok($c->isConnected());
    $c->close();
});

test('framing: half a frame then silence is a timeout', function () {
    $c = quickClient(0.5);
    registry()->steer([['on' => 'domain:check', 'do' => 'partial']]);
    throwsKind(fn () => $c->domain->check(['example.in']), NixiEppException::TIMEOUT);
});

test('framing: no answer at all is a timeout', function () {
    $c = quickClient(0.4);
    registry()->steer([['on' => 'domain:check', 'do' => 'silent']]);
    throwsKind(fn () => $c->domain->check(['example.in']), NixiEppException::TIMEOUT);
});

test('framing: a closed connection is a transport error (retryable)', function () {
    $c = quickClient();
    registry()->steer([['on' => 'domain:check', 'do' => 'close']]);
    $e = throwsKind(fn () => $c->domain->check(['example.in']), NixiEppException::TRANSPORT, 'closed the connection');
    eq(true, $e->retryable);
});

test('framing: an answer that is not XML is a protocol error', function () {
    $c = quickClient();
    registry()->steer([['on' => 'domain:check', 'do' => 'garbage']]);
    throwsKind(fn () => $c->domain->check(['example.in']), NixiEppException::PROTOCOL, 'not well-formed');
});

test('framing: a command over 4 MiB is refused before sending, and the session stays usable', function () {
    // Validation keeps every public command far below 4 MiB (checks go five names at a time), so
    // the frame guard is reached through the session directly.
    $c = quickClient();
    registry()->clearLog();
    $session = (new ReflectionProperty($c, 'session'))->getValue($c);
    ok($session instanceof AllsWeb\NixiEpp\Internal\Session);
    throwsKind(fn () => $session->run('domain:info', '<info>' . str_repeat('x', 4194304) . '</info>'), NixiEppException::VALIDATION, 'frame limit');
    ok($c->isConnected());
    eq(true, $c->domain->check(['after-big-example.in'])->available('after-big-example.in'));
    $c->close();
    eq(['domain:check', 'logout'], registry()->commands());
});
