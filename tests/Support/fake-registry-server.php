<?php

declare(strict_types=1);

/*
 * The fake .IN registry: real RFC 5734 framing over real TLS on 127.0.0.1, never anything else.
 * The handshake requires a client certificate signed by the test client CA (a rogue one is
 * refused). Serves one connection at a time and exits when its parent closes stdin.
 *
 *   php fake-registry-server.php --cert F --key F --ca F --state DIR --clid ID --pw PW [--ext a,b] [--tls12]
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
 * Every frame received is appended to <state>/log.jsonl as {"command": ..., "xml": ...}.
 */

require __DIR__ . '/FakeRegistry.php';

use AllsWeb\NixiEpp\Tests\Support\FakeRegistry;

$o = getopt('', ['cert:', 'key:', 'ca:', 'state:', 'clid:', 'pw:', 'ext::', 'tls12']);
foreach (['cert', 'key', 'ca', 'state', 'clid', 'pw'] as $k) {
    if (!is_string($o[$k] ?? null) || $o[$k] === '') {
        fwrite(STDERR, "missing --$k\n");
        exit(2);
    }
}
$ext = isset($o['ext']) && is_string($o['ext'])
    ? array_values(array_filter(explode(',', $o['ext'])))
    : [FakeRegistry::NS_SECDNS, FakeRegistry::NS_RGP, FakeRegistry::NS_IDN, FakeRegistry::NS_FEE, FakeRegistry::NS_LAUNCH];
$registry = new FakeRegistry($o['clid'], $o['pw'], $o['state'], $ext);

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
    while ($data !== '') {
        $n = @fwrite($conn, $data);
        if ($n === false || $n === 0) {
            return false;
        }
        $data = substr($data, $n);
    }
    return true;
}

function frame(string $xml): string
{
    return pack('N', strlen($xml) + 4) . $xml;
}

function readFrame($conn): ?string
{
    $read = static function (int $n) use ($conn): ?string {
        $buf = '';
        while (strlen($buf) < $n) {
            $c = @fread($conn, $n - strlen($buf));
            if ($c === false || $c === '') {
                if (feof($conn) || stream_get_meta_data($conn)['timed_out']) {
                    return null;
                }
                continue;
            }
            $buf .= $c;
        }
        return $buf;
    };
    $h = $read(4);
    if ($h === null) {
        return null;
    }
    $len = unpack('N', $h)[1];
    if ($len < 4 || $len > 4194304) {
        return null;
    }
    return $len === 4 ? '' : $read($len - 4);
}

function commandName(DOMDocument $doc): string
{
    $root = $doc->documentElement;
    $first = null;
    foreach ($root?->childNodes ?? [] as $n) {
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
    $type = $obj === null ? 'unknown' : substr((string) $obj->prefix, 0, 16);
    return $type . ':' . $verb->localName;
}

while (true) {
    if (parentGone()) {
        exit(0);
    }
    $conn = @stream_socket_accept($server, 0.5);
    if ($conn === false) {
        continue; // timeout, or a handshake the server refused (rogue certificate)
    }
    stream_set_timeout($conn, 60);
    $params = stream_context_get_params($conn);
    $peer = $params['options']['ssl']['peer_certificate'] ?? null;
    $peerInfo = $peer ? openssl_x509_parse($peer) : null;
    $session = ['loggedIn' => false, 'peerCn' => is_array($peerInfo) ? ($peerInfo['subject']['CN'] ?? null) : null];

    if (!writeAll($conn, frame($registry->greeting()))) {
        fclose($conn);
        continue;
    }
    while (($xml = readFrame($conn)) !== null) {
        $doc = new DOMDocument();
        $command = @$doc->loadXML($xml) ? commandName($doc) : 'unparsable';
        file_put_contents($o['state'] . '/log.jsonl', json_encode(['command' => $command, 'xml' => $xml]) . "\n", FILE_APPEND);
        $clTRID = null;
        if ($command !== 'unparsable') {
            $x = new DOMXPath($doc);
            $x->registerNamespace('e', FakeRegistry::NS_EPP);
            $t = trim((string) $x->evaluate('string(/e:epp/e:command/e:clTRID)'));
            $clTRID = $t === '' ? null : $t;
        }
        $d = directive($o['state'], $command);
        $do = $d['do'] ?? null;
        if ($do === 'close') {
            break;
        }
        if ($do === 'silent') {
            continue;
        }
        if ($do === 'oversize') {
            writeAll($conn, pack('N', 5 * 1048576));
            break;
        }
        if ($do === 'bad_length') {
            writeAll($conn, pack('N', 2));
            break;
        }
        if ($do === 'garbage') {
            writeAll($conn, frame('this is not xml <'));
            continue;
        }
        if ($do === 'doctype') {
            writeAll($conn, frame('<?xml version="1.0"?><!DOCTYPE epp [<!ENTITY x SYSTEM "file:///etc/passwd">]><epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><response><result code="1000"><msg>&x;</msg></result><trID><clTRID>' . FakeRegistry::esc((string) $clTRID) . '</clTRID><svTRID>X</svTRID></trID></response></epp>'));
            continue;
        }
        if ($command === 'unparsable') {
            writeAll($conn, frame(FakeRegistry::response(2001, null)));
            continue;
        }
        if ($do === 'code') {
            $code = (int) $d['code'];
            writeAll($conn, frame(FakeRegistry::response($code, $clTRID, '', '', '', $d['msg'] ?? null)));
            if ($code >= 2500) {
                break;
            }
            continue;
        }
        if ($do === 'no_cltrid') {
            writeAll($conn, frame(FakeRegistry::response((int) ($d['code'] ?? 2001), null)));
            continue;
        }
        if ($do === 'echo_secret') {
            preg_match_all('#<(?:\w+:)?pw>(.*?)</(?:\w+:)?pw>#s', $xml, $m);
            $secret = htmlspecialchars_decode(end($m[1]) ?: '', ENT_QUOTES | ENT_XML1);
            $e = FakeRegistry::esc($secret);
            $extra = '<extValue><value><domain:authInfo xmlns:domain="' . FakeRegistry::NS_DOMAIN . '"><domain:pw>' . $e . '</domain:pw></domain:authInfo></value><reason>authInfo ' . $e . ' is not valid</reason></extValue>';
            writeAll($conn, frame(FakeRegistry::response(2005, $clTRID, '', '', $extra, 'Parameter value syntax error: ' . $secret)));
            continue;
        }
        try {
            $answer = $registry->handle($doc, $session, $clTRID);
        } catch (Throwable $e) {
            $answer = ['xml' => FakeRegistry::response(2400, $clTRID, '', '', '', 'fake registry: ' . $e->getMessage()), 'close' => false];
        }
        $out = $answer['xml'];
        if ($do === 'wrong_cltrid') {
            $out = str_replace('<clTRID>' . FakeRegistry::esc((string) $clTRID) . '</clTRID>', '<clTRID>SOMEONE-ELSE-1</clTRID>', $out);
        }
        if ($do === 'slow') {
            usleep((int) $d['ms'] * 1000);
        }
        if ($do === 'trickle') {
            foreach (str_split(frame($out)) as $byte) {
                if (!writeAll($conn, $byte)) {
                    break;
                }
                usleep((int) $d['ms'] * 1000);
            }
            continue;
        }
        if ($do === 'partial') {
            $f = frame($out);
            writeAll($conn, substr($f, 0, intdiv(strlen($f), 2)));
            continue;
        }
        writeAll($conn, frame($out));
        if ($answer['close']) {
            break;
        }
    }
    @fclose($conn);
}
