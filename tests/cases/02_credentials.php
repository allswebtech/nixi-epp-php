<?php

declare(strict_types=1);

use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\NixiEppException;
use AllsWeb\NixiEpp\Tests\Support\Certs;

/** @param array<string, mixed> $over */
function report(array $over = [], ?int $now = null): AllsWeb\NixiEpp\CredentialReport
{
    return NixiEppClient::checkCredentials(array_merge([
        'environment' => 'ote',
        'clientId' => Certs::CLIENT_ID,
        'certificate' => Certs::path('client'),
        'privateKey' => Certs::path('clientKey'),
    ], $over), $now);
}

test('credentials: a good certificate and RSA 4096 key give a clean report', function () {
    $r = report();
    eq([], $r->problems);
    eq([], $r->warnings);
    ok($r->ok());
    eq(Certs::CLIENT_ID, $r->subject);
    eq('Test Registry Client Root CA', $r->issuer);
    eq('RSA', $r->keyType);
    eq(4096, $r->keyBits);
    eq(0, $r->chainCertificates);
    ok($r->daysLeft >= 363 && $r->daysLeft <= 365, 'about a year left');
    ok((bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $r->notAfter), 'ISO 8601 UTC notAfter');
});

test('credentials: the report never holds key material', function () {
    $r = report(['privateKey' => Certs::pem('clientKey')]);
    $all = json_encode($r);
    notContains('PRIVATE KEY', (string) $all);
    $keyBody = explode("\n", Certs::pem('clientKey'))[1];
    notContains($keyBody, (string) $all);
});

test('credentials: PEM strings, leaf + chain and a combined file are accepted', function () {
    eq([], report(['certificate' => Certs::pem('client'), 'privateKey' => Certs::pem('clientKey')])->problems);
    $r = report(['certificate' => Certs::path('clientChain')]);
    eq([], $r->problems);
    eq(1, $r->chainCertificates);
    eq([], report(['certificate' => Certs::path('clientCombined'), 'privateKey' => Certs::path('clientCombined')])->problems);
});

test('credentials: an expired certificate is refused, with what to do', function () {
    $r = report(['certificate' => Certs::path('clientExpired')]);
    ok(!$r->ok());
    contains('expired on', $r->problems[0]);
    contains('registry console', $r->problems[0]);
    // And the same certificate checked a year from now:
    contains('expired on', report([], time() + 400 * 86400)->problems[0]);
});

test('credentials: a certificate that is not valid yet is refused', function () {
    contains('not valid before', report([], time() - 86400)->problems[0]);
});

test('credentials: a key that does not belong to the certificate is refused', function () {
    contains('does not belong to the certificate', report(['privateKey' => Certs::path('otherKey')])->problems[0]);
});

test('credentials: a chain listed before the leaf is refused with the right order', function () {
    $p = report(['certificate' => Certs::path('clientChainWrongOrder')])->problems;
    eq(1, count($p));
    contains('lists the CA chain before your own certificate', $p[0]);
});

test('credentials: a CSR given as the certificate is refused', function () {
    contains('certificate signing request (CSR)', report(['certificate' => Certs::path('clientCsr')])->problems[0]);
});

test('credentials: a key given as the certificate, a missing file and garbage are refused', function () {
    contains('holds a private key, not a certificate', report(['certificate' => Certs::path('clientKey')])->problems[0]);
    contains('certificate is not a PEM string, a base64-encoded PEM or the path of a readable file (a value of 23 characters)', report(['certificate' => '/nonexistent/client.pem'])->problems[0]);
    contains('no PEM private key', report(['privateKey' => Certs::path('client')])->problems[0]);
});

test('credentials: a value that is not a readable file is never quoted, in any field', function () {
    // The body of a PEM key without its header, as people paste it into environment variables.
    $keyBody = implode('', array_slice(explode("\n", trim(Certs::pem('clientKey'))), 1, -1));
    foreach (['privateKey', 'certificate', 'caFile'] as $field) {
        $over = [$field => $keyBody] + ($field === 'caFile' ? ['host' => '127.0.0.1'] : []);
        $all = json_encode(report($over));
        notContains(substr($keyBody, 0, 40), (string) $all, $field);
        notContains(substr($keyBody, -40), (string) $all, $field);
    }
});

test('credentials: a base64-encoded PEM (one line, as in an environment variable) is accepted', function () {
    $r = report(['certificate' => base64_encode(Certs::pem('client')), 'privateKey' => base64_encode(Certs::pem('clientKey'))]);
    eq([], $r->problems);
    eq(Certs::CLIENT_ID, $r->subject);
});

test('credentials: an encrypted key needs its passphrase, and a wrong one is named', function () {
    contains('encrypted: pass its passphrase', report(['privateKey' => Certs::path('clientKeyEncrypted')])->problems[0]);
    contains('passphrase does not open', report(['privateKey' => Certs::path('clientKeyEncrypted'), 'passphrase' => 'wrong-pass'])->problems[0]);
    eq([], report(['privateKey' => Certs::path('clientKeyEncrypted'), 'passphrase' => Certs::PASSPHRASE])->problems);
});

test('credentials: a warning under 30 days left, and none of it stops a connection', function () {
    $r = report(['certificate' => Certs::path('clientShort')]);
    ok($r->ok());
    contains('days left', $r->warnings[0]);
});

test('credentials: a warning for an RSA key under 4096 bits', function () {
    $r = report(['certificate' => Certs::path('smallClient'), 'privateKey' => Certs::path('smallKey')]);
    ok($r->ok());
    eq(2048, $r->keyBits);
    contains('RSA keys of at least 4096 bits', $r->warnings[0]);
});

test('credentials: a warning when the certificate common name is not the clientId', function () {
    $r = report(['certificate' => Certs::path('clientOtherCn')]);
    ok($r->ok());
    contains('is not the clientId', $r->warnings[0]);
    contains('EPP 2200', $r->warnings[0]);
});

test('credentials: a CA file with expired CAs is fine while one is valid; all expired is refused', function () {
    $r = report(['host' => '127.0.0.1', 'caFile' => Certs::path('serverCaBundle')]);
    eq([], $r->problems);
    contains('every certificate in caFile has expired', report(['host' => '127.0.0.1', 'caFile' => Certs::path('expiredCa')])->problems[0]);
});

test('credentials: the bundled server CAs are the TRS 2026 roots, valid to March 2031', function () {
    foreach (['production' => 'TRS Production Server Root CA 2026', 'ote' => 'TRS OT&E Server Root CA 2026'] as $env => $cn) {
        $pem = (string) file_get_contents(dirname(__DIR__, 2) . "/resources/ca/$env.pem");
        $info = openssl_x509_parse($pem);
        ok(is_array($info));
        eq($cn, $info['subject']['CN']);
        eq('Tucows Registry Services', $info['subject']['O']);
        eq('2031-03-04', gmdate('Y-m-d', $info['validTo_time_t']));
        notContains('PRIVATE KEY', $pem);
        eq([], report(['environment' => $env])->problems, "$env report");
    }
});

test('credentials: connect() refuses bad credentials before opening any connection', function () {
    // Port 1 on 127.0.0.1: had a connection been tried, the error would be connect, not config.
    $c = new NixiEppClient([
        'environment' => 'ote', 'clientId' => Certs::CLIENT_ID, 'password' => 'Secret-Pass1',
        'certificate' => Certs::path('clientExpired'), 'privateKey' => Certs::path('clientKey'),
        'caFile' => Certs::path('serverCa'), 'host' => '127.0.0.1', 'port' => 1,
    ]);
    throwsKind(fn () => $c->connect(), NixiEppException::CONFIG, 'not connecting: the client certificate expired');
});
