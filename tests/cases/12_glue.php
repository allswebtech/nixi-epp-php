<?php

declare(strict_types=1);

use AllsWeb\NixiEpp\Internal\Validate;
use AllsWeb\NixiEpp\NixiEppException;

// Name server addresses and glue, as measured on OT&E (12 Dec 2026): a documentation address is
// refused with 2306 ("forbidden by rule for 192.0.2.0/24, Reserved for TEST-NET-1 RFC5737"), and a
// host inside .in without an address with 2308 ("requires glue"). The library refuses both first.
//
// The public addresses in these tests (198.41.0.x, 2001:503:ba3e::x) lie in a root server
// operator's block. Nothing ever connects to them: they only have to be public.

test('glue: name server addresses must be public unicast addresses', function () {
    foreach ([
        '0.0.0.0' => 'unspecified', '0.1.2.3' => 'this network', '10.1.2.3' => 'private', '100.64.0.1' => 'shared',
        '127.0.0.1' => 'loopback', '169.254.1.1' => 'link-local', '172.16.5.4' => 'private', '172.31.255.255' => 'private',
        '192.0.0.8' => 'IETF protocol', '192.0.2.53' => 'TEST-NET-1', '192.88.99.1' => '6to4', '192.168.1.1' => 'private',
        '198.18.0.1' => 'benchmarking', '198.19.255.1' => 'benchmarking', '198.51.100.7' => 'TEST-NET-2', '203.0.113.10' => 'TEST-NET-3',
        '224.0.0.251' => 'multicast', '239.1.1.1' => 'multicast', '240.0.0.1' => 'reserved', '255.255.255.255' => 'broadcast',
        '::' => 'unspecified', '::1' => 'loopback', '::ffff:198.41.0.4' => 'IPv4-mapped', '64:ff9b::c629:4' => 'translation',
        '100::1' => 'discard', '2001::1' => 'Teredo', '2001:2::1' => 'benchmarking', '2001:db8::53' => 'documentation',
        '2002:c629:4::1' => '6to4', '3fff::1' => 'documentation', 'fc00::1' => 'unique local', 'fd12:3456::1' => 'unique local',
        'fe80::1' => 'link-local', 'fec0::1' => 'site-local', 'ff02::1' => 'multicast', '4000::1' => 'not a global unicast',
    ] as $ip => $why) {
        $e = throwsKind(fn () => Validate::hostAddresses([$ip], 'addrs'), NixiEppException::VALIDATION, $why);
        contains('addrs[0]', $e->getMessage(), "the field is named for $ip");
    }
    eq(['198.41.0.4', '2001:503:ba3e::2:30'], Validate::hostAddresses(['198.41.0.4', '2001:0503:BA3E:0::2:30'], 'addrs'));
    eq(['172.32.0.1', '100.128.0.1', '192.0.3.1', '1.1.1.1'], Validate::hostAddresses(['172.32.0.1', '100.128.0.1', '192.0.3.1', '1.1.1.1'], 'addrs'), 'just outside the reserved blocks');
});

test('glue: host create and update refuse a non-public address before sending; removing one still works', function () {
    [$reg, $c] = flow();
    $reg->clearLog();
    throwsKind(fn () => $c->host->create('ns1.glue-doc.in', ['192.0.2.53']), NixiEppException::VALIDATION, 'RFC 5737');
    throwsKind(fn () => $c->host->create('ns1.glue-doc.in', ['198.41.0.4', '2001:db8::53']), NixiEppException::VALIDATION, 'addrs[1]');
    throwsKind(fn () => $c->host->update('ns1.glue-doc.in', ['add' => ['addrs' => ['10.0.0.1']]]), NixiEppException::VALIDATION, 'changes.add.addrs[0]');
    throwsKind(fn () => $c->host->setAddresses('ns1.glue-doc.in', ['127.0.0.1']), NixiEppException::VALIDATION, 'loopback');
    throwsKind(fn () => $c->domain->setNameservers('nsset.in', [['name' => 'ns1.nsset.in', 'addrs' => ['192.168.0.1']]]), NixiEppException::VALIDATION, 'nameservers[0].addrs[0]');
    eq([], $reg->commands(), 'nothing was sent');
    $c->host->create('ns1.glue-old.in', ['198.41.0.4']);
    eq(1000, $c->host->update('ns1.glue-old.in', ['rem' => ['addrs' => ['192.0.2.53']], 'add' => ['addrs' => ['198.41.0.5']]])->code, 'a rem may name any address');
    $c->close();
});

test('glue: a host inside .in needs an address, a host elsewhere does not', function () {
    [$reg, $c, $id] = flow();
    $reg->clearLog();
    $e = throwsKind(fn () => $c->host->create('ns1.no-glue.in'), NixiEppException::VALIDATION, 'glue');
    contains('ns1.no-glue.in', $e->getMessage());
    throwsKind(fn () => $c->host->create('ns1.no-glue.co.in', []), NixiEppException::VALIDATION, 'glue');
    throwsKind(fn () => $c->host->create('ns1.no-glue.xn--h2brj9c', []), NixiEppException::VALIDATION, 'glue');
    eq([], $reg->commands(), 'nothing was sent');
    eq(1000, $c->host->create('ns1.example.net')->code, 'an external host takes no address');

    // ensure() and setNameservers() check every missing host before creating any.
    $reg->clearLog();
    throwsKind(fn () => $c->host->ensure(['ns5.example.net', 'ns5.no-glue.in']), NixiEppException::VALIDATION, 'ns5.no-glue.in');
    eq(['host:check'], $reg->commands(), 'no host was created');
    $c->domain->create(['name' => 'glue-set.in', 'registrant' => $id, 'contacts' => []]);
    $reg->clearLog();
    throwsKind(fn () => $c->domain->setNameservers('glue-set.in', ['ns6.example.net', 'ns1.glue-set.in']), NixiEppException::VALIDATION, 'glue');
    eq(['domain:info', 'host:check'], $reg->commands(), 'no host was created and the domain was not changed');
    $r = $c->domain->setNameservers('glue-set.in', ['ns6.example.net', ['name' => 'ns1.glue-set.in', 'addrs' => ['198.41.0.4']]]);
    eq(['ns6.example.net', 'ns1.glue-set.in'], $r->hostsCreated);

    // An existing host inside .in can be used without addresses, and keeps at least one.
    $c->host->ensure(['ns1.glue-set.in']);
    throwsKind(fn () => $c->host->setAddresses('ns1.glue-set.in', []), NixiEppException::VALIDATION, 'glue');
    $c->close();
});

test('glue: names under .भारत (xn--h2brj9c), which the .IN Registry also runs, are accepted', function () {
    eq('example.xn--h2brj9c', Validate::domainName('Example.XN--H2BRJ9C'));
    eq('xn--11b5bs3a9aj6g.xn--h2brj9c', Validate::domainName('xn--11b5bs3a9aj6g.xn--h2brj9c'));
    eq('परीक्षा.भारत', Validate::unicode('xn--11b5bs3a9aj6g.xn--h2brj9c'));
    if (function_exists('idn_to_ascii')) {
        eq('xn--11b5bs3a9aj6g.xn--h2brj9c', Validate::domainName('परीक्षा.भारत'));
    }
    throwsKind(fn () => Validate::domainName('a.b.c.xn--h2brj9c'), NixiEppException::VALIDATION, 'too many labels');
    throwsKind(fn () => Validate::domainName('example.com'), NixiEppException::VALIDATION, '.भारत');
});

test('glue: the registry keeps contact ids in lower case, and results use its form', function () {
    [$reg, $c, $id] = flow();
    $made = $c->contact->create(['id' => 'MIXED_Case1', 'name' => 'Case Test', 'street' => ['1 Lane'], 'city' => 'Pune', 'cc' => 'IN', 'voice' => '+91.2011111111', 'email' => 'case@example.in']);
    eq('mixed_case1', $made->id, 'the id the registry answered');
    eq(false, $c->contact->check(['MIXED_CASE1'])->available('MIXED_CASE1'), 'ids are compared without case');
    $c->domain->create(['name' => 'case-roles.in', 'registrant' => $id, 'contacts' => ['tech' => 'mixed_case1']]);
    $reg->clearLog();
    eq([], $c->domain->setContacts('case-roles.in', ['tech' => 'MIXED_CASE1'])->changed, 'the same contact in another case is no change');
    eq(['domain:info'], $reg->commands());
    $c->close();
});
