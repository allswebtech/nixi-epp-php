<?php

declare(strict_types=1);

use AllsWeb\NixiEpp\Internal\Response;
use AllsWeb\NixiEpp\Internal\Validate;
use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\NixiEppException;
use AllsWeb\NixiEpp\Tests\Support\Certs;
use AllsWeb\NixiEpp\Tests\Support\Files;
use AllsWeb\NixiEpp\Tests\Support\Registry;

// Findings of the independent review of main @157105b, each with the test that proved it.

/** No secret in the message, the trace (string and arguments) or any previous exception. @param list<string> $secrets */
function noSecretAnywhere(Throwable $e, array $secrets, string $what): void
{
    for ($x = $e, $depth = 0; $x !== null; $x = $x->getPrevious(), $depth++) {
        foreach ($secrets as $s) {
            notContains($s, $x->getMessage(), "$what: message ($depth)");
            notContains($s, $x->getTraceAsString(), "$what: trace string ($depth)");
            notContains($s, print_r($x->getTrace(), true), "$what: trace arguments ($depth)");
        }
    }
}

/** Runs $fn, which must throw a NixiEppException, with exception arguments switched on. */
function throwsWithArgs(callable $fn): NixiEppException
{
    $old = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0'); // the built-in default; Docker php images ship no php.ini
    try {
        $fn();
    } catch (NixiEppException $e) {
        return $e;
    } finally {
        ini_set('zend.exception_ignore_args', (string) $old);
    }
    throw new RuntimeException('expected a NixiEppException');
}

test('review: no secret reaches an exception trace, on any throwing path (PHP 8.1 has no SensitiveParameter)', function () {
    $reg = new Registry();
    $c = $reg->client();
    $c->connect();
    $all = [Registry::PASSWORD];
    $code = 'Owner-Code-77';
    noSecretAnywhere(throwsWithArgs(fn () => $c->domain->transferRequest('not-there-77-example.in', ['authInfo' => $code])), [$code, ...$all], 'transferRequest');
    noSecretAnywhere(throwsWithArgs(fn () => $c->domain->transferQuery('not-there-77-example.in', ['authInfo' => $code])), [$code, ...$all], 'transferQuery');
    noSecretAnywhere(throwsWithArgs(fn () => $c->domain->resetAuthCode('not-there-99-example.in', 'New-Code-0099')), ['New-Code-0099', ...$all], 'resetAuthCode');
    noSecretAnywhere(throwsWithArgs(fn () => $c->domain->info('foreign-example.in', ['authInfo' => 'Wrong-Code-55'])), ['Wrong-Code-55', ...$all], 'info with a wrong authInfo');
    noSecretAnywhere(throwsWithArgs(fn () => $c->domain->create(['name' => 'foreign-example.in', 'registrant' => 'other_1', 'contacts' => [], 'authInfo' => 'Create-Code-11'])), ['Create-Code-11', ...$all], 'create on a taken name');
    noSecretAnywhere(throwsWithArgs(fn () => $c->contact->create(['name' => 'A', 'street' => ['1 Road'], 'city' => 'Pune', 'cc' => 'IN', 'voice' => '+91.2011111111', 'email' => 'a@example.in', 'authInfo' => 'bad code 9'])), ['bad code 9', ...$all], 'contact create with an invalid authInfo');
    noSecretAnywhere(throwsWithArgs(fn () => $c->contact->update('other_1', ['chg' => ['authInfo' => 'Contact-Code-3']])), ['Contact-Code-3', ...$all], 'contact update refused');
    // A broken connection while a command with a secret is in flight.
    $reg->steer([['on' => 'domain:transfer', 'do' => 'close']]);
    noSecretAnywhere(throwsWithArgs(fn () => $c->domain->transferRequest('foreign-example.in', ['authInfo' => $code])), [$code, ...$all], 'transport failure');
    $c->close();

    // The login password and a new one.
    noSecretAnywhere(throwsWithArgs(fn () => $reg->client(['password' => 'Wrong-Pass-1'])->connect()), ['Wrong-Pass-1'], 'a refused login');
    noSecretAnywhere(throwsWithArgs(fn () => new NixiEppClient($reg->options(['password' => 'Far-Too-Long-Password-1']))), ['Far-Too-Long-Password-1'], 'a refused password option');
    $c = $reg->client();
    $c->connect();
    $reg->steer([['on' => 'login', 'do' => 'code', 'code' => 2200]]);
    noSecretAnywhere(throwsWithArgs(fn () => $c->changePassword('New-Pass-2027')), ['New-Pass-2027', ...$all], 'changePassword on PHP ' . PHP_VERSION);
});

test('review: print_r, var_dump and var_export of the client and its command groups never show a secret', function () {
    $reg = new Registry();
    $key = Certs::pem('clientKeyEncrypted');
    $c = $reg->client(['privateKey' => $key, 'passphrase' => 'test-passphrase']);
    $body = explode("\n", trim($key))[1];
    $secrets = [Registry::PASSWORD, 'test-passphrase', $body];
    $check = static function (string $when) use ($c, $secrets): void {
        foreach (['client' => $c, 'domain' => $c->domain, 'host' => $c->host, 'contact' => $c->contact, 'poll' => $c->poll] as $label => $o) {
            ob_start();
            var_dump($o);
            $dump = (string) ob_get_clean();
            foreach ($secrets as $s) {
                notContains($s, print_r($o, true), "print_r(\$$label) $when");
                notContains($s, $dump, "var_dump(\$$label) $when");
            }
        }
    };
    $check('before connect');
    foreach (['client' => $c, 'domain' => $c->domain, 'host' => $c->host] as $label => $o) {
        foreach ($secrets as $s) {
            notContains($s, var_export($o, true), "var_export(\$$label)");
        }
    }
    $c->connect();
    $check('while connected');
    $c->close();
});

test('review: php.ini openssl.capath adds no trust: only the configured CA is trusted', function () {
    // A rogue server whose certificate the configured caFile never signed, and a php.ini CA folder
    // that trusts exactly that certificate.
    $reg = new Registry(['cert' => 'serverSelfSigned']);
    $dir = Files::tempDir('capath');
    $pem = Certs::pem('serverSelfSigned');
    $parsed = openssl_x509_parse($pem);
    file_put_contents($dir . '/' . (is_array($parsed) ? $parsed['hash'] : 'x') . '.0', $pem);
    $opts = $dir . '/options.json';
    file_put_contents($opts, json_encode($reg->options()));
    foreach ([[], ['-d', 'openssl.capath=' . $dir], ['-d', 'openssl.capath=' . $dir, '-d', 'openssl.cafile=' . $dir . '/' . $parsed['hash'] . '.0']] as $ini) {
        $p = proc_open([PHP_BINARY, ...$ini, dirname(__DIR__) . '/Support/capath-child.php', $opts], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = trim((string) stream_get_contents($pipes[1]));
        $err = trim((string) stream_get_contents($pipes[2]));
        proc_close($p);
        eq('refused server_cert', $out, 'with php.ini ' . (implode(' ', $ini) ?: 'defaults') . ($err !== '' ? " (stderr: $err)" : ''));
    }
    eq([], $reg->commands(), 'the rogue server never received a login');
});

test('review: the fake registry honours hosts= exactly as RFC 5731 says', function () {
    [, $c, $id] = flow(['allowDocumentationAddresses' => true]);
    $c->host->ensure(['ns1.example.net']);
    $c->domain->create(['name' => 'hosts-attr-example.in', 'registrant' => $id, 'contacts' => [], 'nameservers' => ['ns1.example.net']]);
    $c->host->create('ns1.hosts-attr-example.in', ['203.0.113.4']);
    foreach (['all' => [['ns1.example.net'], ['ns1.hosts-attr-example.in']], 'del' => [['ns1.example.net'], []], 'sub' => [[], ['ns1.hosts-attr-example.in']], 'none' => [[], []]] as $hosts => [$ns, $sub]) {
        $i = $c->domain->info('hosts-attr-example.in', ['hosts' => $hosts]);
        eq([$ns, $sub], [$i->nameservers, $i->hosts], "hosts=\"$hosts\"");
    }
    $c->close();
});

test('review: an answer with an unbound namespace prefix is refused', function () {
    $xml = '<?xml version="1.0"?><epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><response><result code="1000"><msg>ok</msg></result>'
        . '<bad:resData><bad:x/></bad:resData><trID><clTRID>A-1</clTRID><svTRID>S</svTRID></trID></response></epp>';
    throwsKind(fn () => Response::parse($xml), NixiEppException::PROTOCOL, 'namespace');
});

test('review: the contact ids the README shows pass the library\'s own check', function () {
    $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');
    preg_match_all('/\b(EXAMPLE_[A-Z0-9]+)\b/', $readme, $m);
    ok($m[1] !== [], 'the README shows contact ids');
    foreach (array_unique($m[1]) as $id) {
        eq($id, Validate::contactId($id), "README contact id $id");
    }
    ok(str_contains($readme, "generateContactId('EXAMPLE');    // EXAMPLE_" ) && (bool) preg_match("/generateContactId\\('EXAMPLE'\\);\\s+\\/\\/ (EXAMPLE_[A-Z0-9]{8})\\b/", $readme), 'README shows a 16-character generated id');
});

test('node review: key material without its PEM header (lines joined with spaces) is named as such and never echoed', function () {
    $ec = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    ok($ec !== false);
    openssl_pkey_export($ec, $pem);
    $lines = array_values(array_filter(explode("\n", trim((string) $pem)), static fn (string $l): bool => !str_starts_with($l, '-----')));
    $joined = implode(' ', $lines);
    ok(strlen($joined) >= 150 && strlen($joined) <= 200, 'an EC P-256 key body: ' . strlen($joined) . ' characters');
    $reg = registry();
    foreach (['privateKey' => $joined, 'certificate' => $joined, 'caFile' => $joined] as $field => $value) {
        $r = NixiEppClient::checkCredentials($reg->options([$field => $value]));
        $text = implode(' | ', [...$r->problems, ...$r->warnings]);
        contains("$field looks like key or certificate material without its PEM header", $text, $field);
        foreach (str_split(str_replace(' ', '', $joined), 8) as $chunk) {
            notContains($chunk, $text, "$field: no part of the value is echoed");
        }
        $e = throwsKind(fn () => $reg->client([$field => $value])->connect(), NixiEppException::CONFIG, 'without its PEM header');
        notContains(substr($lines[0], 0, 16), $e->getMessage());
    }
});

test('node review: the OT&E report folder defaults to the temp folder, never the repository', function () {
    $reg = registry();
    $env = oteEnv($reg, '');
    unset($env['NIXI_OTE_OUT']);
    $r = oteRun($env + ['NIXI_OTE_ONLY' => 'S01']);
    eq(0, $r['exit'], $r['out'] . $r['err']);
    ok((bool) preg_match('/report in (\S+)/', $r['out'], $m), 'the suite prints where the report goes');
    $dir = $m[1];
    ok(str_starts_with($dir, rtrim(sys_get_temp_dir(), '/') . '/nixi-epp-ote-'), "under the temp folder: $dir");
    ok(is_file("$dir/report.json"));
    ok(!str_starts_with($dir, dirname(__DIR__, 2)), 'not inside the repository');
    Files::removeTree($dir);
    contains('ote-report-*/', (string) file_get_contents(dirname(__DIR__, 2) . '/.gitignore'), '.gitignore');
});

test('node review: a U-label must follow the LDH hyphen rules too', function () {
    foreach ([
        'xn----uud6dya0b4bl9h.xn--h2brj9c' => 'begins with a hyphen',   // -परीक्षा.भारत
        'xn----tud6dya0b4bl9h.xn--h2brj9c' => 'ends with a hyphen',     // परीक्षा-.भारत
        'xn-----nnf5f4a8b9b8g.in' => 'positions 3 and 4',               // पर--क्षा.in
        'xn--ab---87i0jtb5c5cr8l.in' => 'positions 3 and 4',            // ab--परीक्षा.in
        'ns1.xn----uud6dya0b4bl9h.in' => 'begins with a hyphen',
        'xn--a9.in' => 'not a valid A-label',
    ] as $name => $why) {
        $validate = str_starts_with($name, 'ns1.') ? fn () => Validate::hostName($name) : fn () => Validate::domainName($name);
        throwsKind($validate, NixiEppException::VALIDATION, $why);
    }
    if (function_exists('idn_to_ascii')) {
        foreach (['-परीक्षा.भारत', 'परीक्षा-.भारत', 'पर--क्षा.in'] as $u) {
            throwsKind(fn () => Validate::domainName($u), NixiEppException::VALIDATION, '');
        }
    }
    eq('xn--11b5bs3a9aj6g.xn--h2brj9c', Validate::domainName('xn--11b5bs3a9aj6g.xn--h2brj9c'), 'a good U-label passes');
});
