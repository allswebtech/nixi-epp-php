<?php

declare(strict_types=1);

use AllsWeb\NixiEpp\Internal\Validate;
use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\NixiEppException;

test('validation: domain names: LDH, lower-cased, two or three labels ending in .in', function () {
    eq('example.in', Validate::domainName(' Example.IN. '));
    eq('example.co.in', Validate::domainName('example.co.in'));
    eq('xn--11b5bs3a9aj6g.in', Validate::domainName('xn--11b5bs3a9aj6g.in'));
    eq('a-b-example.firm.in', Validate::domainName('a-b-example.firm.in'));
    eq('example.newzone.in', Validate::domainName('example.newzone.in'), 'no hard-coded zone list');
    foreach (['example.com', 'in', '.in', 'exa_mple.in', '-example.in', 'example-.in', 'ex--ample.in', 'a.b.co.in',
        str_repeat('a', 64) . '.in', 'exam ple.in', "ex\nample.in", 'example..in'] as $bad) {
        throwsKind(fn () => Validate::domainName($bad), NixiEppException::VALIDATION);
    }
    throwsKind(fn () => Validate::domainName('a.b.co.in'), NixiEppException::VALIDATION, 'too many labels');
    throwsKind(fn () => Validate::domainName('example.com'), NixiEppException::VALIDATION, 'not a .in or .भारत name');
    throwsKind(fn () => Validate::domainName('ab--cd.in'), NixiEppException::VALIDATION, 'not a valid domain name');
    $long = str_repeat(str_repeat('a', 63) . '.', 3) . str_repeat('a', 58) . '.in';
    eq(253, strlen(Validate::hostName($long)));
    throwsKind(fn () => Validate::hostName('a' . $long), NixiEppException::VALIDATION, 'not a valid host name');
});

test('validation: internationalised names are converted with ext-intl, or refused with what to do', function () {
    // The Unicode form of an A-label needs no extension (RFC 3492 decoder).
    eq('परीक्षा.in', Validate::unicode('xn--11b5bs3a9aj6g.in'));
    eq('ns1.परीक्षा.in', Validate::unicode('NS1.xn--11b5bs3a9aj6g.in'));
    eq('plain-example.in', Validate::unicode('plain-example.in'));
    if (function_exists('idn_to_ascii')) {
        eq('xn--11b5bs3a9aj6g.in', Validate::domainName('परीक्षा.in'));
        eq('xn--11b5bs3a9aj6g.co.in', Validate::domainName('परीक्षा.CO.in'));
        eq('ns1.xn--11b5bs3a9aj6g.in', Validate::hostName('ns1.परीक्षा.in'));
        throwsKind(fn () => Validate::domainName("a\u{200D}b.in"), NixiEppException::VALIDATION, 'not a valid internationalised');
    } else {
        throwsKind(fn () => Validate::domainName('परीक्षा.in'), NixiEppException::VALIDATION, 'install the PHP intl extension');
        throwsKind(fn () => Validate::hostName('ns1.परीक्षा.in'), NixiEppException::VALIDATION, 'xn--');
    }
});

test('validation: host names may be outside .in', function () {
    eq('ns1.example.com', Validate::hostName('NS1.Example.com.'));
    throwsKind(fn () => Validate::hostName('localhost'), NixiEppException::VALIDATION);
    throwsKind(fn () => Validate::hostName('ns1.exa mple.com'), NixiEppException::VALIDATION);
});

test('validation: contact ids are 3 to 16 printable ASCII characters without spaces', function () {
    eq('ABC_123-x', Validate::contactId('ABC_123-x'));
    eq('a.b+c', Validate::contactId('a.b+c'));
    foreach (['ab', str_repeat('a', 17), 'a b c', "ab\tc", 'ünï', ''] as $bad) {
        throwsKind(fn () => Validate::contactId($bad), NixiEppException::VALIDATION, '3 to 16');
    }
});

test('validation: phone numbers are +CC.NUMBER', function () {
    eq('+91.9876543210', Validate::phone('+91.9876543210', 'voice'));
    foreach (['9876543210', '+91 98765 43210', '+91-9876543210', '+9123.1', '+91.', '+91.123456789012345', '0091.98765'] as $bad) {
        throwsKind(fn () => Validate::phone($bad, 'voice'), NixiEppException::VALIDATION, '+CC.NUMBER');
    }
});

test('validation: postal fields must be ASCII, and the error names the field', function () {
    eq('Asha Rao', Validate::postal(' Asha Rao ', 'name'));
    throwsKind(fn () => Validate::postal('Āsha Rao', 'name'), NixiEppException::VALIDATION, 'name must be plain ASCII');
    throwsKind(fn () => Validate::postal('Bengaluru ', 'city', 3), NixiEppException::VALIDATION, 'longer than 3');
    $c = registry()->client();
    $c->connect();
    registry()->clearLog();
    $e = throwsKind(fn () => $c->contact->create(['id' => 'ASCII_1', 'name' => 'Asha', 'street' => ['Gāndhi Road'], 'city' => 'Pune', 'cc' => 'IN', 'voice' => '+91.2012345678', 'email' => 'a@example.in']), NixiEppException::VALIDATION, 'street[0] must be plain ASCII');
    eq(false, $e->retryable);
    $c->close();
    eq(['logout'], registry()->commands(), 'nothing was sent for the refused contact');
});

test('validation: auth codes: 6 to 64 printable ASCII without spaces', function () {
    eq('Abc-123', Validate::authCode('Abc-123'));
    foreach (['abc12', str_repeat('a', 65), 'has space', "tab\there", 'ünïcode1'] as $bad) {
        throwsKind(fn () => Validate::authCode($bad), NixiEppException::VALIDATION, '6 to 64');
    }
});

test('validation: the auth code generator is secure, varied and valid', function () {
    $seen = [];
    for ($i = 0; $i < 200; $i++) {
        $code = NixiEppClient::generateAuthCode();
        eq(16, strlen($code));
        ok((bool) preg_match('/[A-Z]/', $code) && (bool) preg_match('/[a-z]/', $code) && (bool) preg_match('/\d/', $code) && (bool) preg_match('/[!=+\-]/', $code), "classes in $code");
        eq($code, Validate::authCode($code));
        $seen[$code] = true;
    }
    eq(200, count($seen));
    eq(32, strlen(NixiEppClient::generateAuthCode(32)));
    throwsKind(fn () => NixiEppClient::generateAuthCode(4), NixiEppException::VALIDATION);
    $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/NixiEppClient.php');
    notContains('mt_rand', $src);
    notContains('rand(', str_replace('random_int(', '', $src));
});

test('validation: contact id generator', function () {
    $id = NixiEppClient::generateContactId('acme');
    ok((bool) preg_match('/^ACME_[A-Z0-9]{10}$/', $id), $id);
    eq($id, Validate::contactId($id));
    ok(NixiEppClient::generateContactId('acme') !== $id);
    eq(16, strlen(NixiEppClient::generateContactId('ABCDEFGH')));
    ok((bool) preg_match('/^[A-Z0-9]{12}$/', NixiEppClient::generateContactId()));
    throwsKind(fn () => NixiEppClient::generateContactId('too-long-prefix'), NixiEppException::VALIDATION, 'prefix');
    throwsKind(fn () => NixiEppClient::generateContactId('a_b'), NixiEppException::VALIDATION, 'prefix');
});

test('validation: dates must be real calendar days; ISO date-times give their UTC day', function () {
    eq('2027-02-28', Validate::date('2027-02-28', 'curExpDate'));
    eq('2028-02-29', Validate::date('2028-02-29', 'curExpDate'));
    foreach (['2027-02-29', '2026-02-30', '2026-13-01', '2026-00-10', '0000-01-01', '26-12-01', '2026/12/01', 'tomorrow'] as $bad) {
        throwsKind(fn () => Validate::date($bad, 'curExpDate'), NixiEppException::VALIDATION, 'curExpDate');
    }
    eq('2026-12-11', Validate::date('2026-12-12T02:00:00+05:30', 'curExpDate'), 'UTC day of an Indian morning');
    eq('2026-12-12', Validate::date('2026-12-12T10:20:30.123Z', 'curExpDate'));
    eq('2026-12-01T04:30:00.000Z', Validate::dateTime('2026-12-01T10:00:00+05:30', 'delTime'));
    throwsKind(fn () => Validate::dateTime('2026-12-01', 'delTime'), NixiEppException::VALIDATION, 'time zone');
});

test('validation: periods are 1 to 10 years', function () {
    eq(1, Validate::years(1));
    eq(10, Validate::years(10));
    foreach ([0, 11, -1] as $bad) {
        throwsKind(fn () => Validate::years($bad), NixiEppException::VALIDATION, '1 to 10');
    }
    $c = registry()->client();
    $c->connect();
    registry()->clearLog();
    throwsKind(fn () => $c->domain->renew('example.in', '2027-01-01', 11), NixiEppException::VALIDATION, '1 to 10');
    throwsKind(fn () => $c->domain->renew('example.in', '2027-02-30', 1), NixiEppException::VALIDATION, 'real calendar date');
    throwsKind(fn () => $c->domain->create(['name' => 'example.in', 'registrant' => 'X1X', 'years' => 0]), NixiEppException::VALIDATION, '1 to 10');
    $c->close();
    eq(['logout'], registry()->commands());
});

test('validation: unknown keys, wrong statuses, DS records and fees are refused before sending', function () {
    $c = registry()->client();
    $c->connect();
    registry()->clearLog();
    throwsKind(fn () => $c->domain->create(['name' => 'example.in', 'registrant' => 'ABC', 'nameserver' => []]), NixiEppException::VALIDATION, 'unknown key "nameserver"');
    throwsKind(fn () => $c->domain->update('example.in', ['add' => ['statuses' => ['serverHold']]]), NixiEppException::VALIDATION, 'a client may set only');
    throwsKind(fn () => $c->domain->update('example.in', []), NixiEppException::VALIDATION, 'nothing to change');
    throwsKind(fn () => $c->domain->update('example.in', ['add' => ['dsData' => [['keyTag' => 1, 'alg' => 8, 'digestType' => 2, 'digest' => 'XYZ']]]]), NixiEppException::VALIDATION, 'hexadecimal');
    throwsKind(fn () => $c->domain->renew('example.in', '2027-01-01', 1, ['fee' => ['amount' => 9.99]]), NixiEppException::VALIDATION, 'decimal amount as a string');
    throwsKind(fn () => $c->domain->check([]), NixiEppException::VALIDATION, 'non-empty list');
    throwsKind(fn () => $c->domain->check(['a-example.in'], ['fee' => ['command' => 'delete']]), NixiEppException::VALIDATION, 'one of create, renew, transfer, restore');
    throwsKind(fn () => $c->domain->restoreReport('example.in', ['preData' => 'a', 'postData' => 'b', 'delTime' => '2026-12-01T00:00:00Z', 'resTime' => '2026-12-01T00:00:00Z', 'resReason' => 'r', 'statements' => []]), NixiEppException::VALIDATION, 'one or two');
    throwsKind(fn () => $c->host->create('ns1.example.in', ['999.1.1.1']), NixiEppException::VALIDATION, 'not an IPv4 or IPv6');
    throwsKind(fn () => $c->poll->ack(''), NixiEppException::VALIDATION, 'message id');
    throwsKind(fn () => $c->contact->create(['id' => 'ABC', 'name' => 'A', 'street' => [], 'city' => 'B', 'cc' => 'IN', 'voice' => '+91.1', 'email' => 'a@b.in']), NixiEppException::VALIDATION, '1 to 3 lines');
    throwsKind(fn () => $c->contact->create(['id' => 'ABC', 'name' => 'A', 'street' => ['s'], 'city' => 'B', 'cc' => 'IND', 'voice' => '+91.1', 'email' => 'a@b.in']), NixiEppException::VALIDATION, 'two-letter');
    throwsKind(fn () => $c->contact->create(['id' => 'ABC', 'name' => 'A', 'street' => ['s'], 'city' => 'B', 'cc' => 'IN', 'voice' => '+91.1', 'email' => 'not-an-email']), NixiEppException::VALIDATION, 'email');
    $c->close();
    eq(['logout'], registry()->commands());
});
