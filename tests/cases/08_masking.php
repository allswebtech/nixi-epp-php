<?php

declare(strict_types=1);

use AllsWeb\NixiEpp\Internal\Mask;
use AllsWeb\NixiEpp\NixiEppException;
use AllsWeb\NixiEpp\Tests\Support\Registry;

test('masking: pw, newPW and authInfo at any depth and with any prefix', function () {
    $xml = '<login><clID>example_in</clID><pw>Secret-Pass1</pw><newPW>New-Pass-22</newPW></login>'
        . '<domain:authInfo><domain:pw roid="R-1">Auth&amp;Code1</domain:pw></domain:authInfo><x:pw a="1">p2p2p2</x:pw>'
        . '<contact:authInfo><contact:ext>ext-secret</contact:ext></contact:authInfo><a><b><loginSec:pw>Long-Long-Long-Pass</loginSec:pw></b></a>';
    $m = Mask::xml($xml);
    foreach (['Secret-Pass1', 'New-Pass-22', 'Auth&amp;Code1', 'p2p2p2', 'ext-secret', 'Long-Long-Long-Pass'] as $s) {
        notContains($s, $m);
    }
    contains('<clID>example_in</clID>', $m);
    contains('<domain:authInfo>***</domain:authInfo>', $m);
    contains('<x:pw a="1">***</x:pw>', $m);
});

test('masking: a truncated document never leaks the secret after an unclosed pw', function () {
    $m = Mask::xml('<epp><command><login><clID>a</clID><pw>Secret-Pass1');
    notContains('Secret-Pass1', $m);
    $m = Mask::xml('<domain:authInfo><domain:pw>Auth-Code-77</domain:pw>');
    notContains('Auth-Code-77', $m);
});

test('masking: free text loses every written form of a secret', function () {
    $t = Mask::text('a S&cr<e>t1 b S&amp;cr&lt;e&gt;t1 c', ['S&cr<e>t1']);
    eq('a *** b *** c', $t);
    // Each special character may be escaped or not, by name or by number, independently.
    $secret = "Ab'c&\"d<e>1";
    foreach ([
        "Ab'c&amp;\"d<e>1",                       // only & escaped
        'Ab&apos;c&amp;&quot;d&lt;e&gt;1',         // all by name
        'Ab&#39;c&#38;&#34;d&#60;e&#62;1',         // all by decimal number
        'Ab&#x27;c&#x26;&#x22;d&#x3C;e&#x3e;1',    // all by hexadecimal number
        'Ab&#039;c&amp;"d&lt;e>1',                 // a mix
        '&#65;b\'c&amp;"d<e>1',                    // an ordinary letter by number
    ] as $form) {
        eq('[***]', Mask::text("[$form]", [$secret]), $form);
    }
});

test('masking: the logger gets masked XML and timings, never the password or an auth code', function () {
    $reg = registry();
    $events = [];
    $c = $reg->client(['logger' => function (array $e) use (&$events) {
        $events[] = $e;
    }]);
    $c->connect();
    $created = $c->domain->create(['name' => 'mask-' . bin2hex(random_bytes(3)) . '-example.in', 'registrant' => 'OTHER_1', 'contacts' => [], 'authInfo' => 'Domain-Auth-9']);
    $info = $c->domain->info($created->name);
    eq('Domain-Auth-9', $info->authInfo, 'the caller still gets the auth code');
    $c->domain->info('foreign-example.in', ['authInfo' => 'Foreign-Auth1']);
    $c->close();
    $all = json_encode($events);
    ok(is_string($all));
    notContains(Registry::PASSWORD, $all);
    notContains('Domain-Auth-9', $all);
    notContains('Foreign-Auth1', $all);
    $types = array_column($events, 'type');
    ok(in_array('connect', $types, true) && in_array('command', $types, true) && in_array('close', $types, true));
    foreach ($events as $e) {
        if ($e['type'] === 'command') {
            ok(is_float($e['ms']) && $e['ms'] >= 0, 'timing');
            contains('<epp', $e['request']);
            contains('<epp', $e['response']);
        }
    }
});

test('masking: an auth code or password the registry echoes never reaches the error', function () {
    $reg = registry();
    $events = [];
    $c = $reg->client(['logger' => function (array $e) use (&$events) {
        $events[] = $e;
    }]);
    $c->connect();
    $reg->steer([['on' => 'domain:transfer', 'do' => 'echo_secret']]);
    $code = 'Echo&<Code>"1';
    $e = throwsKind(fn () => $c->domain->transferRequest('foreign-example.in', ['authInfo' => $code]), NixiEppException::COMMAND, 'EPP 2005');
    $text = $e->getMessage() . ' ' . implode(' ', $e->reasons);
    notContains($code, $text);
    notContains(htmlspecialchars($code, ENT_QUOTES | ENT_XML1), $text);
    contains('***', $text);
    notContains($code, (string) json_encode($events));
    notContains(htmlspecialchars($code, ENT_QUOTES | ENT_XML1), (string) json_encode($events));
    ok($c->isConnected(), 'a 2005 keeps the session');
    $c->close();
});

test('masking: a failed login never shows the password, even when the registry quotes it', function () {
    $reg = registry();
    $reg->steer([['on' => 'login', 'do' => 'echo_secret']]);
    $e = throwsKind(fn () => $reg->client()->connect(), NixiEppException::COMMAND, 'EPP 2005');
    notContains(Registry::PASSWORD, $e->getMessage() . implode(' ', $e->reasons));
    $trace = $e->getTraceAsString();
    notContains(Registry::PASSWORD, $trace);
});
