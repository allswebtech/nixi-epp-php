<?php

declare(strict_types=1);

/*
 * The fake .IN registry: real RFC 5734 framing over real TLS on 127.0.0.1, never anything else.
 * The handshake requires a client certificate signed by the test client CA (a rogue one is
 * refused), and the login must match the certificate's common name. Several sessions are served
 * at once; the process exits when its parent closes stdin.
 *
 *   php fake-registry-server.php --cert F --key F --ca F --state DIR --clid ID --pw PW
 *       [--clid2 ID --pw2 PW] [--ext a,b] [--tls12] [--idle SECONDS] [--seed readme]
 *
 * Prints "PORT <n>" once listening. Steering: <state>/control.json holds a list of directives,
 * each consumed by the next command it applies to ("on": command name, optional):
 *   code {code, msg?}   answer with this result code (2500-2502 then close)
 *   wrong_cltrid        answer with another clTRID          no_cltrid {code}   answer without clTRID
 *   silent              never answer                         slow {ms}          wait, then answer
 *   trickle {ms}        answer one byte at a time            oversize           announce a 5 MiB frame
 *   bad_length          announce a length of 2               garbage            answer "not xml"
 *   doctype             answer with a DOCTYPE and an ENTITY  close              close without answering
 *   partial             send half a frame, then wait         echo_secret        answer 2005 quoting the pw it got
 *   mojibake            answer normally, with an IDN domain:name echoed as its U-label read as Latin-1
 * Every frame received is appended to <state>/log.jsonl as {"command": ..., "xml": ...}.
 */

require __DIR__ . '/FakeRegistry.php';

use AllsWeb\NixiEpp\Tests\Support\FakeRegistry;

$o = getopt('', ['cert:', 'key:', 'ca:', 'state:', 'clid:', 'pw:', 'clid2::', 'pw2::', 'ext::', 'tls12', 'idle::', 'seed::']);
foreach (['cert', 'key', 'ca', 'state', 'clid', 'pw'] as $k) {
    if (!is_string($o[$k] ?? null) || $o[$k] === '') {
        fwrite(STDERR, "missing --$k\n");
        exit(2);
    }
}
$ext = isset($o['ext']) && is_string($o['ext'])
    ? array_values(array_filter(explode(',', $o['ext'])))
    : [FakeRegistry::NS_SECDNS, FakeRegistry::NS_RGP, FakeRegistry::NS_IDN, FakeRegistry::NS_FEE, FakeRegistry::NS_LAUNCH];
$accounts = [$o['clid'] => $o['pw']];
if (is_string($o['clid2'] ?? null) && is_string($o['pw2'] ?? null)) {
    $accounts[$o['clid2']] = $o['pw2'];
}
$idle = isset($o['idle']) && is_string($o['idle']) ? (float) $o['idle'] : 0.0;
$registry = new FakeRegistry($accounts, $o['state'], $ext, isset($o['seed']) && is_string($o['seed']) ? $o['seed'] : '');

$ctx = stream_context_create(['ssl' => [
    'local_cert' => $o['cert'],
    'local_pk' => $o['key'],
    'cafile' => $o['ca'],
    'verify_peer' => true,
    'verify_peer_name' => false,
    'allow_self_signed' => false,
    'capture_peer_cert' => true,
    'crypto_method' => isset($o['tls12']) ? STREAM_CRYPTO_METHOD_TLSv1_2_SERVER : (STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER),
]]);
$server = @stream_socket_server('tls://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if ($server === false) {
    fwrite(STDERR, "listen failed: $errstr\n");
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
echo 'PORT ' . substr($name, strrpos($name, ':') + 1) . "\n";

function parentGone(): bool
{
    $r = [STDIN];
    $w = $e = null;
    if (@stream_select($r, $w, $e, 0) > 0) {
        return fgets(STDIN) === false && feof(STDIN);
    }
    return false;
}

function directive(string $state, string $command): ?array
{
    $file = "$state/control.json";
    if (!is_file($file)) {
        return null;
    }
    $list = json_decode((string) file_get_contents($file), true);
    if (!is_array($list)) {
        return null;
    }
    foreach ($list as $i => $d) {
        if (!isset($d['on']) || $d['on'] === $command) {
            array_splice($list, $i, 1);
            file_put_contents($file, json_encode($list));
            return $d;
        }
    }
    return null;
}

function writeAll($conn, string $data): bool
{
    stream_set_blocking($conn, true);
    try {
        while ($data !== '') {
            $n = @fwrite($conn, $data);
            if ($n === false || $n === 0) {
                return false;
            }
            $data = substr($data, $n);
        }
        return true;
    } finally {
        stream_set_blocking($conn, false);
    }
}

function frame(string $xml): string
{
    return pack('N', strlen($xml) + 4) . $xml;
}

function commandName(DOMDocument $doc): string
{
    $first = null;
    foreach ($doc->documentElement?->childNodes ?? [] as $n) {
        if ($n instanceof DOMElement) {
            $first = $n;
            break;
        }
    }
    if ($first === null || $first->localName === 'hello') {
        return 'hello';
    }
    $verb = null;
    foreach ($first->childNodes as $n) {
        if ($n instanceof DOMElement) {
            $verb = $n;
            break;
        }
    }
    if ($verb === null) {
        return 'unknown';
    }
    if (in_array($verb->localName, ['login', 'logout', 'poll'], true)) {
        return $verb->localName;
    }
    $obj = null;
    foreach ($verb->childNodes as $n) {
        if ($n instanceof DOMElement) {
            $obj = $n;
            break;
        }
    }
    return ($obj === null ? 'unknown' : substr((string) $obj->prefix, 0, 16)) . ':' . $verb->localName;
}

/**
 * Answers one frame. Returns false when the connection must close.
 *
 * @param array{loggedIn: bool, peerCn: ?string, clid: ?string} $session
 */
function answer($conn, string $xml, array &$session, FakeRegistry $registry, string $state): bool
{
    $doc = new DOMDocument();
    $command = @$doc->loadXML($xml) ? commandName($doc) : 'unparsable';
    file_put_contents($state . '/log.jsonl', json_encode(['command' => $command, 'xml' => $xml]) . "\n", FILE_APPEND);
    $clTRID = null;
    if ($command !== 'unparsable') {
        $x = new DOMXPath($doc);
        $x->registerNamespace('e', FakeRegistry::NS_EPP);
        $t = trim((string) $x->evaluate('string(/e:epp/e:command/e:clTRID)'));
        $clTRID = $t === '' ? null : $t;
    }
    $d = directive($state, $command);
    $do = $d['do'] ?? null;
    switch ($do) {
        case 'close':
            return false;
        case 'silent':
            return true;
        case 'oversize':
            writeAll($conn, pack('N', 5 * 1048576));
            return false;
        case 'bad_length':
            writeAll($conn, pack('N', 2));
            return false;
        case 'garbage':
            writeAll($conn, frame('this is not xml <'));
            return true;
        case 'doctype':
            writeAll($conn, frame('<?xml version="1.0"?><!DOCTYPE epp [<!ENTITY x SYSTEM "file:///etc/passwd">]><epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><response><result code="1000"><msg>&x;</msg></result><trID><clTRID>' . FakeRegistry::esc((string) $clTRID) . '</clTRID><svTRID>X</svTRID></trID></response></epp>'));
            return true;
    }
    if ($command === 'unparsable') {
        return writeAll($conn, frame(FakeRegistry::response(2001, null)));
    }
    if ($do === 'code') {
        $code = (int) $d['code'];
        writeAll($conn, frame(FakeRegistry::response($code, $clTRID, '', '', '', $d['msg'] ?? null)));
        return $code < 2500;
    }
    if ($do === 'no_cltrid') {
        return writeAll($conn, frame(FakeRegistry::response((int) ($d['code'] ?? 2001), null)));
    }
    if ($do === 'echo_secret') {
        preg_match_all('#<(?:\w+:)?(?:pw|newPW)>(.*?)</(?:\w+:)?(?:pw|newPW)>#s', $xml, $m);
        $secret = htmlspecialchars_decode(end($m[1]) ?: '', ENT_QUOTES | ENT_XML1);
        $e = FakeRegistry::esc($secret);
        $extra = '<extValue><value><domain:authInfo xmlns:domain="' . FakeRegistry::NS_DOMAIN . '"><domain:pw>' . $e . '</domain:pw></domain:authInfo></value><reason>authInfo ' . $e . ' is not valid</reason></extValue>';
        return writeAll($conn, frame(FakeRegistry::response(2005, $clTRID, '', '', $extra, 'Parameter value syntax error: ' . $secret)));
    }
    try {
        $out = $registry->handle($doc, $session, $clTRID);
        if ($do === 'mojibake') {
            $out['xml'] = (string) preg_replace_callback('#<domain:name>(xn--[^<]*)</domain:name>#', static function (array $m) use ($registry): string {
                $u = (string) ($registry->domains[$m[1]]['uname'] ?? $m[1]);
                return '<domain:name>' . FakeRegistry::esc(FakeRegistry::mojibake($u)) . '</domain:name>';
            }, $out['xml']);
        }
    } catch (Throwable $e) {
        $out = ['xml' => FakeRegistry::response(2400, $clTRID, '', '', '', 'fake registry: ' . $e->getMessage()), 'close' => false];
    }
    $xmlOut = $out['xml'];
    if ($do === 'wrong_cltrid') {
        $xmlOut = str_replace('<clTRID>' . FakeRegistry::esc((string) $clTRID) . '</clTRID>', '<clTRID>SOMEONE-ELSE-1</clTRID>', $xmlOut);
    }
    if ($do === 'slow') {
        usleep((int) $d['ms'] * 1000);
    }
    if ($do === 'trickle') {
        foreach (str_split(frame($xmlOut)) as $byte) {
            if (!writeAll($conn, $byte)) {
                return false;
            }
            usleep((int) $d['ms'] * 1000);
        }
        return true;
    }
    if ($do === 'partial') {
        $f = frame($xmlOut);
        writeAll($conn, substr($f, 0, intdiv(strlen($f), 2)));
        return true;
    }
    return writeAll($conn, frame($xmlOut)) && !$out['close'];
}

/** @var array<int, array{sock: resource, buf: string, session: array{loggedIn: bool, peerCn: ?string, clid: ?string}, seen: float}> $conns */
$conns = [];
$nextId = 1;
while (true) {
    if (parentGone()) {
        exit(0);
    }
    $read = [$server];
    foreach ($conns as $c) {
        $read[] = $c['sock'];
    }
    $w = $e = null;
    if (@stream_select($read, $w, $e, 0, 200000) === false) {
        usleep(50000);
        continue;
    }
    foreach ($read as $sock) {
        if ($sock === $server) {
            $conn = @stream_socket_accept($server, 2);
            if ($conn === false) {
                continue; // a handshake the server refused (rogue certificate) or a timeout
            }
            $params = stream_context_get_params($conn);
            $peer = $params['options']['ssl']['peer_certificate'] ?? null;
            $info = $peer ? openssl_x509_parse($peer) : null;
            stream_set_blocking($conn, false);
            if (!writeAll($conn, frame($registry->greeting()))) {
                @fclose($conn);
                continue;
            }
            $conns[$nextId++] = ['sock' => $conn, 'buf' => '', 'session' => ['loggedIn' => false, 'peerCn' => is_array($info) ? ($info['subject']['CN'] ?? null) : null, 'clid' => null], 'seen' => microtime(true)];
            continue;
        }
        foreach ($conns as $id => &$c) {
            if ($c['sock'] !== $sock) {
                continue;
            }
            $closed = false;
            // Drain everything readable, including what OpenSSL holds decrypted.
            while (true) {
                $chunk = @fread($sock, 65536);
                if ($chunk === false || $chunk === '') {
                    $closed = feof($sock);
                    break;
                }
                $c['buf'] .= $chunk;
            }
            $c['seen'] = microtime(true);
            while (strlen($c['buf']) >= 4) {
                $len = unpack('N', substr($c['buf'], 0, 4))[1];
                if ($len < 4 || $len > 4194304) {
                    $closed = true;
                    break;
                }
                if (strlen($c['buf']) < $len) {
                    break;
                }
                $xml = substr($c['buf'], 4, $len - 4);
                $c['buf'] = substr($c['buf'], $len);
                if (!answer($sock, $xml, $c['session'], $registry, $o['state'])) {
                    $closed = true;
                    break;
                }
            }
            if ($closed) {
                @fclose($sock);
                unset($conns[$id]);
            }
            break;
        }
        unset($c);
    }
    if ($idle > 0) {
        foreach ($conns as $id => $c) {
            if (microtime(true) - $c['seen'] > $idle) {
                @fclose($c['sock']);
                unset($conns[$id]);
            }
        }
    }
}
