<?php

declare(strict_types=1);

use AllsWeb\NixiEpp\Internal\Response;
use AllsWeb\NixiEpp\Internal\Xml;
use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\NixiEppException;
use AllsWeb\NixiEpp\Tests\Support\Registry;
use AllsWeb\NixiEpp\Tests\Support\Schema;

test('xml: user values are escaped, never spliced in raw', function () {
    $reg = registry();
    $c = $reg->client();
    $c->connect();
    $reg->clearLog();
    $c->contact->create(['id' => 'ESC_1', 'name' => 'A & B <Tom> "Q" \'S\'', 'org' => '</contact:org><x>', 'street' => ['1 <Main> & Co'], 'city' => 'Pune', 'cc' => 'in', 'voice' => '+91.2012345678', 'email' => 'a@example.in']);
    $xml = $reg->log()[0]['xml'];
    contains('A &amp; B &lt;Tom&gt; &quot;Q&quot; &apos;S&apos;', $xml);
    contains('&lt;/contact:org&gt;&lt;x&gt;', $xml);
    notContains('<x>', $xml);
    eq([], Schema::errors($xml));
    $info = $c->contact->info('ESC_1');
    eq('A & B <Tom> "Q" \'S\'', $info->name);
    eq('</contact:org><x>', $info->org);
    eq('IN', $info->cc);
    $c->close();
});

test('xml: control characters and invalid UTF-8 never reach the XML', function () {
    throwsKind(fn () => Xml::esc("a\x01b"), NixiEppException::VALIDATION, 'control character');
    throwsKind(fn () => Xml::esc("a\xC3\x28"), NixiEppException::VALIDATION, 'UTF-8');
    eq('a&amp;b', Xml::esc('a&b'));
});

test('xml: an answer with a DOCTYPE or ENTITY is refused (no XXE)', function () {
    $c = quickClient();
    registry()->steer([['on' => 'domain:check', 'do' => 'doctype']]);
    throwsKind(fn () => $c->domain->check(['a-j-example.in']), NixiEppException::PROTOCOL, 'DOCTYPE');
    throwsKind(fn () => Xml::parse('<?xml version="1.0"?><!DOCTYPE epp><epp xmlns="urn:ietf:params:xml:ns:epp-1.0"/>'), NixiEppException::PROTOCOL, 'DOCTYPE');
    // UTF-16 hides the DOCTYPE from a byte search; the parsed document still has it.
    $ascii = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE epp [<!ENTITY x "y">]><epp xmlns="urn:ietf:params:xml:ns:epp-1.0"/>';
    $utf16 = "\xFE\xFF" . implode('', array_map(static fn (string $ch): string => "\x00" . $ch, str_split($ascii)));
    throwsKind(fn () => Xml::parse($utf16), NixiEppException::PROTOCOL);
});

test('xml: parsing is namespace-aware: any prefix works, a look-alike namespace does not', function () {
    $xml = '<?xml version="1.0"?><e:epp xmlns:e="urn:ietf:params:xml:ns:epp-1.0"><e:response><e:result code="1000"><e:msg>ok</e:msg></e:result>'
        . '<e:resData><zz:chkData xmlns:zz="urn:ietf:params:xml:ns:domain-1.0"><zz:cd><zz:name avail="true">a-example.in</zz:name></zz:cd></zz:chkData></e:resData>'
        . '<e:trID><e:clTRID>T-1</e:clTRID><e:svTRID>S-1</e:svTRID></e:trID></e:response></e:epp>';
    $r = Response::parse($xml);
    eq(1000, $r->code);
    eq('T-1', $r->clTRID);
    ok($r->data(Xml::NS_DOMAIN, 'chkData') !== null);
    $fake = str_replace('urn:ietf:params:xml:ns:epp-1.0', 'urn:example:not-epp', $xml);
    throwsKind(fn () => Response::parse($fake), NixiEppException::PROTOCOL, 'not an EPP document');
});

test('xml: every command the library sends validates against the IETF schemas (and fee-0.7)', function () {
    $reg = new Registry();
    $reg->clearLog();
    $c = $reg->client(['allowDocumentationAddresses' => true]);
    $c->connect();
    $id = 'XSD_' . substr(bin2hex(random_bytes(4)), 0, 6);
    $c->domain->check(['xsd-a-example.in', 'xsd-b-example.co.in'], ['fee' => ['command' => 'create', 'years' => 2, 'currency' => 'USD']]);
    $c->domain->check(['xsd-a-example.in'], ['fee' => ['command' => 'restore']]);
    $c->contact->check([$id]);
    $c->contact->create(['id' => $id, 'name' => 'Asha Rao', 'org' => 'Example Pvt Ltd', 'street' => ['12 MG Road', 'Floor 3'], 'city' => 'Bengaluru', 'sp' => 'KA', 'pc' => '560001', 'cc' => 'IN', 'voice' => '+91.8012345678', 'fax' => '+91.8012345679', 'email' => 'asha@example.in']);
    $c->contact->info($id);
    $c->contact->update($id, ['add' => ['statuses' => ['clientDeleteProhibited']], 'rem' => ['statuses' => ['clientUpdateProhibited']], 'chg' => ['name' => 'Asha R', 'street' => ['1 New Road'], 'city' => 'Mysuru', 'cc' => 'IN', 'voice' => '+91.8212345678', 'email' => 'a@example.in', 'authInfo' => 'New-Contact-Code1']]);
    $c->host->check(['ns1.xsd-a-example.in', 'ns1.example.net']);
    $c->host->create('ns1.example.net');
    $c->domain->create(['name' => 'xsd-a-example.in', 'years' => 2, 'registrant' => $id, 'contacts' => ['admin' => $id, 'tech' => $id, 'billing' => $id], 'nameservers' => ['ns1.example.net'],
        'dsData' => [['keyTag' => 12345, 'alg' => 13, 'digestType' => 2, 'digest' => str_repeat('AB', 32)]], 'fee' => ['amount' => '19.98', 'currency' => 'USD']]);
    $c->host->create('ns1.xsd-a-example.in', ['203.0.113.10', '2001:db8::10']);
    $c->host->info('ns1.xsd-a-example.in');
    $c->host->update('ns1.xsd-a-example.in', ['add' => ['addrs' => ['203.0.113.11'], 'statuses' => ['clientDeleteProhibited']], 'rem' => ['addrs' => ['203.0.113.10']]]);
    $c->host->setAddresses('ns1.xsd-a-example.in', ['203.0.113.12', '2001:db8::10']);
    $c->host->ensure(['ns1.example.net', 'ns2.example.net']);
    $info = $c->domain->info('xsd-a-example.in', ['hosts' => 'all']);
    $c->domain->info('foreign-example.in', ['authInfo' => 'Foreign-Auth1']);
    $c->domain->update('xsd-a-example.in', ['add' => ['statuses' => ['clientHold'], 'dsData' => [['keyTag' => 2, 'alg' => 8, 'digestType' => 2, 'digest' => str_repeat('CD', 32)]]],
        'rem' => ['statuses' => ['clientHold'], 'dsData' => 'all'], 'chg' => ['authInfo' => 'Another-Code1']]);
    $c->domain->update('xsd-a-example.in', ['rem' => ['dsData' => [['keyTag' => 2, 'alg' => 8, 'digestType' => 2, 'digest' => str_repeat('CD', 32)]]]]);
    $c->domain->update('xsd-a-example.in', ['add' => ['contacts' => [['type' => 'tech', 'id' => $id]]], 'rem' => ['contacts' => [['type' => 'tech', 'id' => $id]]], 'chg' => ['registrant' => $id]]);
    $c->domain->setNameservers('xsd-a-example.in', ['ns2.example.net', ['name' => 'ns3.xsd-a-example.in', 'addrs' => ['203.0.113.30']]]);
    $c->domain->setLock('xsd-a-example.in', true);
    $c->domain->setContacts('xsd-a-example.in', ['admin' => $id]);
    $c->domain->resetAuthCode('xsd-a-example.in');
    $c->domain->renew('xsd-a-example.in', (string) $info->date->exDate, 1, ['fee' => ['amount' => '9.99']]);
    $c->domain->transferQuery('incoming-example.in');
    $c->domain->transferRequest('foreign-example.in', ['authInfo' => 'Foreign-Auth1', 'years' => 1, 'fee' => ['amount' => '9.99', 'currency' => 'USD']]);
    $c->domain->transferCancel('foreign-example.in');
    $c->domain->transferReject('incoming-example.in');
    $c->domain->update('xsd-a-example.in', ['rem' => ['statuses' => ['clientTransferProhibited']]]);
    $c->domain->create(['name' => 'aged-xsd-example.in', 'registrant' => $id, 'contacts' => []]);
    $c->domain->delete('aged-xsd-example.in');
    $c->domain->restore('aged-xsd-example.in', ['fee' => ['amount' => '30.00']]);
    $c->domain->restoreReport('aged-xsd-example.in', ['preData' => 'ns1.example.net', 'postData' => 'ns1.example.net', 'delTime' => '2026-12-01T10:00:00Z', 'resTime' => '2026-12-02T10:00:00+05:30',
        'resReason' => 'Registrant error', 'statements' => ['This registrar has not restored the domain to assume its rights.', 'The information in this report is true.'], 'other' => 'none'], ['fee' => ['amount' => '30.00', 'currency' => 'USD']]);
    $c->poll->request();
    $c->poll->ack('42');
    $c->hello();
    $c->close();
    $checked = 0;
    foreach ($reg->log() as $entry) {
        eq([], Schema::errors($entry['xml']), $entry['command']);
        $checked++;
    }
    ok($checked >= 28, "validated $checked documents");
    eq(true, in_array('logout', array_column($reg->log(), 'command'), true));
});

test('xml: registry reasons are read from <value><msg> (as the .IN Registry writes them) and from <extValue><reason>', function () {
    $head = '<?xml version="1.0" encoding="UTF-8"?><epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><response><result code="2004"><msg>Parameter value range error</msg>';
    $tail = '</result><trID><clTRID>A-1</clTRID><svTRID>S-1</svTRID></trID></response></epp>';
    $value = AllsWeb\NixiEpp\Internal\Response::parse($head . '<value><msg>cannot renew example.in - incorrect expiry date: 2028-12-12 08:34:03.790153 vs 2027-12-12 00:00:00</msg></value>' . $tail);
    eq(['cannot renew example.in - incorrect expiry date: 2028-12-12 08:34:03.790153 vs 2027-12-12 00:00:00'], $value->reasons);
    $ext = AllsWeb\NixiEpp\Internal\Response::parse($head . '<extValue><value><domain:name xmlns:domain="urn:ietf:params:xml:ns:domain-1.0">example.in</domain:name></value><reason>bad date</reason></extValue>' . $tail);
    eq(['bad date', 'example.in'], $ext->reasons);
});
