<?php

declare(strict_types=1);

use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\NixiEppException;
use AllsWeb\NixiEpp\Tests\Support\Registry;

/** clTRIDs of every command logged by the registry. @return list<string> */
function sentClTRIDs(Registry $reg): array
{
    $out = [];
    foreach ($reg->log() as $entry) {
        if (preg_match('#<clTRID>([^<]+)</clTRID>#', $entry['xml'], $m)) {
            $out[] = $m[1];
        }
    }
    return $out;
}

test('session: every command carries a unique clTRID with the prefix', function () {
    $reg = registry();
    $reg->clearLog();
    $c = $reg->client(['clTRIDPrefix' => 'ACME']);
    $c->connect();
    $r = $c->domain->check(['a-one-example.in']);
    $c->domain->check(['a-two-example.in']);
    $c->close();
    $ids = sentClTRIDs($reg);
    eq(4, count($ids));
    eq(4, count(array_unique($ids)));
    foreach ($ids as $id) {
        ok(str_starts_with($id, 'ACME-') && strlen($id) <= 64, "clTRID $id");
    }
    eq($ids[1], $r->clTRID);
    ok(is_string($r->svTRID) && $r->svTRID !== '');
});

test('session: an answer with another clTRID is refused, the session is out of step, and nothing more is sent (no logout)', function () {
    $reg = registry();
    $c = $reg->client();
    $c->connect();
    $reg->clearLog();
    $reg->steer([['on' => 'domain:create', 'do' => 'wrong_cltrid']]);
    $e = throwsKind(fn () => $c->domain->create(['name' => 'desync-example.in', 'registrant' => 'OTHER_1', 'contacts' => []]), NixiEppException::PROTOCOL, 'out of step');
    eq(true, $e->retryable);
    contains('SOMEONE-ELSE-1', $e->getMessage());
    eq(false, $c->isConnected());
    throwsKind(fn () => $c->domain->check(['x-after-example.in']), NixiEppException::PROTOCOL, 'not sent: the session is out of step');
    $c->close();
    $c->close();
    eq(['domain:create'], $reg->commands(), 'no check and no logout after the desync');
});

test('session: 2502 (session limit) ends the session: retryable command error, no logout', function () {
    $reg = registry();
    $c = $reg->client();
    $c->connect();
    $reg->clearLog();
    $reg->steer([['on' => 'domain:info', 'do' => 'code', 'code' => 2502]]);
    $e = throwsKind(fn () => $c->domain->info('foreign-example.in'), NixiEppException::COMMAND, 'EPP 2502');
    eq(2502, $e->eppCode);
    eq(true, $e->retryable);
    eq(false, $c->isConnected());
    $c->close();
    eq(['domain:info'], $reg->commands());
});

test('session: a 2502 at login is a retryable command error, not an auth error', function () {
    $reg = registry();
    $reg->steer([['on' => 'login', 'do' => 'code', 'code' => 2502]]);
    $e = throwsKind(fn () => $reg->client()->connect(), NixiEppException::COMMAND, 'EPP 2502');
    eq(true, $e->retryable);
});

test('session: a timeout takes the session out of step; close() sends no logout', function () {
    $reg = registry();
    $c = $reg->client(['timeouts' => ['read' => 0.4]]);
    $c->connect();
    $reg->clearLog();
    $reg->steer([['on' => 'host:check', 'do' => 'silent']]);
    throwsKind(fn () => $c->host->check(['ns1.example.com']), NixiEppException::TIMEOUT);
    $c->close();
    eq(['host:check'], $reg->commands());
});

test('session: after an error result the session stays in step; withSession logs out', function () {
    $reg = registry();
    $reg->clearLog();
    $c = $reg->client();
    $e = throwsKind(fn () => $c->withSession(fn (NixiEppClient $c) => $c->domain->info('missing-domain-example.in')), NixiEppException::COMMAND, 'EPP 2303');
    eq(false, $e->retryable);
    eq(['login', 'domain:info', 'logout'], $reg->commands());
});

test('session: withSession logs out when the callback throws its own error, and returns its value', function () {
    $reg = registry();
    $reg->clearLog();
    $c = $reg->client();
    throwsClass(fn () => $c->withSession(function (NixiEppClient $c) {
        $c->hello();
        throw new RuntimeException('app error');
    }), RuntimeException::class, 'app error');
    eq(['login', 'hello', 'logout'], $reg->commands());
    eq('ok', $c->withSession(fn () => 'ok'));
});

test('session: withSession cannot be nested, and the outer session survives the attempt', function () {
    $reg = registry();
    $reg->clearLog();
    $c = $reg->client();
    $c->withSession(function (NixiEppClient $c) {
        throwsKind(fn () => $c->withSession(fn () => null), NixiEppException::CONFIG, 'cannot be nested');
        ok($c->isConnected(), 'the outer session is still open');
        eq(true, $c->domain->check(['nested-ok-example.in'])->available('nested-ok-example.in'));
    });
    eq(['login', 'domain:check', 'logout'], $reg->commands());
});

test('session: a logger that sends a command from inside a command is refused, not interleaved', function () {
    $reg = registry();
    $holder = new stdClass();
    $holder->client = null;
    $holder->errors = [];
    $c = $reg->client(['logger' => function (array $e) use ($holder) {
        if (($e['type'] ?? '') === 'command' && ($e['command'] ?? '') === 'domain:check' && $holder->client !== null) {
            try {
                $holder->client->hello();
            } catch (NixiEppException $x) {
                $holder->errors[] = $x->getMessage();
            }
        }
    }]);
    $holder->client = $c;
    $c->connect();
    eq(true, $c->domain->check(['reentry-example.in'])->available('reentry-example.in'));
    ok(count($holder->errors) === 1 && str_contains($holder->errors[0], 'busy'), 're-entry refused: ' . implode(' | ', $holder->errors));
    ok($c->isConnected());
    $holder->client = null;
    $c->close();
});

test('session: an answer without clTRID is never given ours', function () {
    $reg = registry();
    $c = $reg->client();
    $c->connect();
    $reg->steer([['on' => 'domain:check', 'do' => 'no_cltrid', 'code' => 1000]]);
    $e = throwsKind(fn () => $c->domain->check(['stamp-example.in']), NixiEppException::PROTOCOL, 'no clTRID');
    eq(null, $e->clTRID, 'the answer had none');
});

test('session: withSession sends no logout after a desync', function () {
    $reg = registry();
    $reg->clearLog();
    $reg->steer([['on' => 'domain:check', 'do' => 'wrong_cltrid']]);
    throwsKind(fn () => $reg->client()->withSession(fn (NixiEppClient $c) => $c->domain->check(['a-b-example.in'])), NixiEppException::PROTOCOL);
    eq(['login', 'domain:check'], $reg->commands());
});

test('session: an answer without clTRID takes the session out of step, error result or not', function () {
    $reg = registry();
    foreach ([2001, 1000] as $code) {
        $c = $reg->client();
        $c->connect();
        $reg->clearLog();
        $reg->steer([['on' => 'domain:check', 'do' => 'no_cltrid', 'code' => $code]]);
        throwsKind(fn () => $c->domain->check(['a-c-example.in']), NixiEppException::PROTOCOL, 'no clTRID');
        eq(false, $c->isConnected(), "out of step after a $code without clTRID");
        $c->close();
        eq(['domain:check'], $reg->commands(), 'no logout after it');
    }
});

test('session: changePassword logs in with newPW, keeps the session, and later logins use the new password', function () {
    $reg = new Registry();
    $c = $reg->client();
    $c->connect();
    $reg->clearLog();
    eq(1000, $c->changePassword('New-Secret-22')->code);
    ok($c->isConnected());
    $log = $reg->log();
    eq(['logout', 'login'], array_column($log, 'command'));
    contains('<newPW>New-Secret-22</newPW>', $log[1]['xml']);
    eq([], AllsWeb\NixiEpp\Tests\Support\Schema::errors($log[1]['xml']));
    $c->close();
    $c->connect();
    contains('<pw>New-Secret-22</pw>', $reg->log()[3]['xml']);
    $c->close();
    throwsKind(fn () => $reg->client(['password' => Registry::PASSWORD])->connect(), NixiEppException::AUTH, 'EPP 2200');
    throwsKind(fn () => $c->changePassword(str_repeat('x', 17)), NixiEppException::VALIDATION, 'longer than 16');
    throwsKind(fn () => $c->changePassword('short'), NixiEppException::VALIDATION, '6 to 16');
    throwsKind(fn () => $c->changePassword('New-Secret-22'), NixiEppException::VALIDATION, 'differ');
});

test('session: the new password never reaches a log or an error', function () {
    $reg = new Registry();
    $events = [];
    $c = $reg->client(['logger' => function (array $e) use (&$events) {
        $events[] = $e;
    }]);
    $c->connect();
    $reg->steer([['on' => 'login', 'do' => 'echo_secret']]);
    $e = throwsKind(fn () => $c->changePassword('New-Secret-33'), NixiEppException::COMMAND, 'EPP 2005');
    notContains('New-Secret-33', $e->getMessage() . implode(' ', $e->reasons));
    foreach ($events as $ev) {
        foreach ($ev as $v) {
            if (is_string($v)) {
                notContains('New-Secret-33', $v);
                notContains(Registry::PASSWORD, $v);
            }
        }
    }
});

test('session: a wrong password is an auth error that warns about lock-out', function () {
    $reg = registry();
    $reg->clearLog();
    $e = throwsKind(fn () => $reg->client(['password' => 'Wrong-Pass1'])->connect(), NixiEppException::AUTH, 'EPP 2200');
    eq(false, $e->retryable);
    eq(2200, $e->eppCode);
    contains('lock the account', $e->getMessage());
    notContains('Wrong-Pass1', $e->getMessage());
    eq(['login'], $reg->commands());
});

test('session: a certificate whose CN is not the clientId is refused at login (auth)', function () {
    $reg = registry();
    throwsKind(fn () => $reg->client(['clientId' => 'other_in'])->connect(), NixiEppException::AUTH, 'does not match certificate');
});

test('session: commands before connect() are config errors and send nothing', function () {
    $c = registry()->client();
    throwsKind(fn () => $c->domain->check(['a-e-example.in']), NixiEppException::CONFIG, 'call connect() first');
    throwsKind(fn () => $c->hello(), NixiEppException::CONFIG, 'connect()');
});

test('session: connect() twice is refused while open; after a dead session it reconnects', function () {
    $reg = registry();
    $c = $reg->client();
    $c->connect();
    throwsKind(fn () => $c->connect(), NixiEppException::CONFIG, 'already connected');
    $reg->steer([['on' => 'domain:check', 'do' => 'close']]);
    throwsKind(fn () => $c->domain->check(['a-f-example.in']), NixiEppException::TRANSPORT);
    $c->connect();
    eq(true, $c->domain->check(['a-g-example.in'])->available('a-g-example.in'));
    $c->close();
});

test('session: login asks only for the extensions the greeting offers and this library uses', function () {
    $reg = new Registry(['ext' => ['urn:ietf:params:xml:ns:secDNS-1.1', 'urn:ietf:params:xml:ns:launch-1.0']]);
    $c = $reg->client();
    $c->connect();
    $login = $reg->log()[0]['xml'];
    contains('<extURI>urn:ietf:params:xml:ns:secDNS-1.1</extURI>', $login);
    notContains('launch-1.0', $login);
    notContains('fee-0.7', $login);
    notContains('rgp-1.0', $login);
    throwsKind(fn () => $c->domain->check(['a-h-example.in'], ['fee' => ['command' => 'create']]), NixiEppException::VALIDATION, 'did not offer');
    throwsKind(fn () => $c->domain->restore('a-h-example.in'), NixiEppException::VALIDATION, 'did not offer');
    $c->close();
});

test('session: hello keeps the session and returns the greeting; health reports timings', function () {
    $reg = registry();
    $c = $reg->client();
    $c->connect();
    eq('nixi EPP Server - test', $c->hello()->serverId);
    ok($c->isConnected());
    $h = $c->health();
    ok($c->isConnected(), 'health on an open session leaves it open');
    ok($h->helloMs > 0 && $h->loginMs > 0 && $h->connectMs > 0 && $h->totalMs >= $h->helloMs);
    eq(null, $h->loginCode, 'the session was already open');
    $c->close();
    $reg->clearLog();
    $h = $reg->client()->health();
    eq('nixi EPP Server - test', $h->greeting->serverId);
    eq(1000, $h->loginCode);
    eq(['login', 'hello', 'logout'], $reg->commands(), 'health opened the session, so it closed it');
});

test('session: a client left open logs out when it is destroyed', function () {
    $reg = registry();
    $reg->clearLog();
    (function () use ($reg) {
        $c = $reg->client();
        $c->connect();
    })();
    gc_collect_cycles();
    eq(['login', 'logout'], $reg->commands());
});

test('session: a logger that throws does not break the session', function () {
    $reg = registry();
    $c = $reg->client(['logger' => function () {
        throw new RuntimeException('logger broke');
    }]);
    $c->connect();
    eq(true, $c->domain->check(['a-i-example.in'])->available('a-i-example.in'));
    $c->close();
});

test('session: a session the registry closed while idle shows as closed, and nothing is sent on it', function () {
    $reg = new Registry(['idle' => 0.4]);
    $c = $reg->client();
    $c->connect();
    ok($c->isConnected());
    $deadline = microtime(true) + 5;
    while ($c->isConnected() && microtime(true) < $deadline) {
        usleep(50000);
    }
    eq(false, $c->isConnected(), 'the closed connection is noticed without sending anything');
    $reg->clearLog();
    throwsKind(fn () => $c->domain->check(['idle-gone-example.in']), NixiEppException::PROTOCOL, 'not sent: the session ended');
    eq([], $reg->commands(), 'nothing was sent on the dead connection');
    $c->connect();
    eq(true, $c->domain->check(['idle-back-example.in'])->available('idle-back-example.in'));
    $c->close();
});
