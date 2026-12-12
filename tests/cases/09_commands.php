<?php

declare(strict_types=1);

use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\NixiEppException;
use AllsWeb\NixiEpp\Tests\Support\Registry;

/** A fresh registry and a connected client with one contact, for a self-contained flow. @return array{Registry, NixiEppClient, string} */
/** @param array<string, mixed> $over client options, e.g. allowDocumentationAddresses for glue */
function flow(array $over = []): array
{
    static $alive = [];
    $reg = new Registry();
    $alive[] = $reg; // the fake registry stops when its object goes away
    $c = $reg->client($over);
    $c->connect();
    // The registry answers with the id in lower case (OT&E): use its form.
    $id = $c->contact->create(['id' => NixiEppClient::generateContactId('T'), 'name' => 'Asha Rao', 'street' => ['12 MG Road'], 'city' => 'Pune', 'cc' => 'IN', 'voice' => '+91.2012345678', 'email' => 'asha@example.in'])->id;
    return [$reg, $c, $id];
}

test('commands: domain check, with and without fees', function () {
    [, $c] = flow();
    $r = $c->domain->check(['free-example.in', 'reserved-example.in', 'FOREIGN-example.in']);
    eq(1000, $r->code);
    eq(true, $r->available('free-example.in'));
    eq(false, $r->available('reserved-example.in'));
    eq('Reserved', $r->item('reserved-example.in')?->reason);
    eq(false, $r->available('foreign-example.in'));
    eq(null, $r->available('never-asked-example.in'));
    eq(3, count($r->domains));
    $f = $c->domain->check(['free-example.in', 'premium-name-example.in'], ['fee' => ['command' => 'create', 'years' => 1]]);
    $quote = $f->item('free-example.in')?->fee;
    ok($quote !== null);
    eq('create', $quote->command);
    eq('INR', $quote->currency);
    eq(1, $quote->years);
    eq('500.00', $quote->total);
    eq('standard', $quote->class);
    $premium = $f->item('premium-name-example.in')?->fee;
    eq('150.50', $premium?->total);
    eq('premium', $premium?->class);
    eq(2, count($premium?->fees ?? []));
    eq(false, $premium?->fees[1]->refundable);
    eq('P5D', $premium?->fees[0]->gracePeriod);
    eq('Premium fee', $premium?->fees[1]->description);
    $c->close();
});

test('commands: domain check sends five names per command and keeps the order asked', function () {
    [$reg, $c] = flow();
    $names = [];
    for ($i = 1; $i <= 12; $i++) {
        $names[] = "batch-$i-example.in";
    }
    $reg->clearLog();
    $r = $c->domain->check([...$names, 'BATCH-1-example.in'], ['fee' => ['command' => 'renew']]);
    eq(['domain:check', 'domain:check', 'domain:check'], $reg->commands());
    eq($names, array_map(static fn ($d) => $d->name, $r->domains));
    eq('500.00', $r->domains[11]->fee?->total);
    eq(1, $r->domains[0]->fee?->years);
    eq(sentClTRIDs($reg)[2], $r->clTRID, 'the result carries the last command\'s ids');
    $c->close();
});

test('commands: an internationalised domain is created with its IDN table (idn-1.0)', function () {
    [$reg, $c, $id] = flow();
    $reg->clearLog();
    // OT&E refused an IDN table under .in (2004); the name goes under .भारत.
    $e = throwsKind(fn () => $c->domain->create(['name' => 'xn--11b5bs3a9aj6g.in', 'registrant' => $id, 'contacts' => [], 'idnTable' => 'hi']), NixiEppException::COMMAND, 'invalid for this tld');
    eq(2004, $e->eppCode);
    $xml = $reg->log()[0]['xml'];
    contains('<idn:table>hi</idn:table>', $xml);
    contains('<idn:uname>परीक्षा.in</idn:uname>', $xml, 'with or without ext-intl');
    eq([], AllsWeb\NixiEpp\Tests\Support\Schema::errors($xml));
    $r = $c->domain->create(['name' => 'xn--11b5bs3a9aj6g.xn--h2brj9c', 'registrant' => $id, 'contacts' => [], 'idnTable' => 'hi']);
    eq('xn--11b5bs3a9aj6g.xn--h2brj9c', $r->name);
    eq('परीक्षा.भारत', $r->uname);
    $xml = $reg->log()[1]['xml'];
    contains('<idn:uname>परीक्षा.भारत</idn:uname>', $xml);
    eq([], AllsWeb\NixiEpp\Tests\Support\Schema::errors($xml));
    throwsKind(fn () => $c->domain->create(['name' => 'plain-example.in', 'registrant' => $id, 'contacts' => [], 'idnTable' => 'hi']), NixiEppException::VALIDATION, 'only for an internationalised name');
    $c->close();
});

test('commands: domain create, info, renew with curExpDate, dates in UTC', function () {
    [, $c, $id] = flow();
    $c->host->create('ns1.example.net');
    $c->host->create('ns2.example.net');
    $r = $c->domain->create(['name' => 'Life-example.in', 'years' => 2, 'registrant' => $id, 'contacts' => ['admin' => $id, 'tech' => $id], 'nameservers' => ['ns1.example.net', 'NS2.example.net']]);
    eq('life-example.in', $r->name);
    eq(16, strlen($r->authInfo), 'a generated auth code is returned');
    ok((bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', (string) $r->exDate), (string) $r->exDate);
    eq(substr((string) $r->exDate, 0, 10), $r->date->exDate);
    eq(substr((string) $r->crDate, 0, 10), $r->date->crDate);
    eq(null, $r->fee);
    eq(false, $r->pending);
    $i = $c->domain->info('life-example.in');
    eq(['ns1.example.net', 'ns2.example.net'], $i->nameservers);
    eq(['admin' => $id, 'tech' => $id], $i->contacts);
    eq([['type' => 'admin', 'id' => $id], ['type' => 'tech', 'id' => $id]], $i->contactList);
    eq($id, $i->registrant);
    eq('example_in', $i->clID);
    eq(true, $i->sponsored);
    eq($r->authInfo, $i->authInfo);
    eq(['ok'], $i->statuses);
    eq(false, $c->domain->info('foreign-example.in', ['hosts' => 'none'])->sponsored);
    $renewed = $c->domain->renew('life-example.in', (string) $i->date->exDate, 3);
    eq((int) substr((string) $i->date->exDate, 0, 4) + 3, (int) substr((string) $renewed->date->exDate, 0, 4));
    // A retried renew with the old curExpDate is refused by the registry (OT&E: 2004 "cannot renew ...
    // incorrect expiry date"): it cannot charge twice.
    $e = throwsKind(fn () => $c->domain->renew('life-example.in', (string) $i->date->exDate, 3), NixiEppException::COMMAND, 'EPP 2004');
    contains('incorrect expiry date', $e->reasons[0] ?? '');
    eq(['renewPeriod'], $c->domain->info('life-example.in')->rgpStatuses, 'a renew ends the add grace period');
    eq(false, $e->retryable);
    $c->close();
});

test('commands: pending create (1001) and errors with registry reasons', function () {
    [, $c, $id] = flow();
    eq(true, $c->domain->create(['name' => 'pending-one-example.in', 'registrant' => $id, 'contacts' => []])->pending);
    $e = throwsKind(fn () => $c->domain->create(['name' => 'pending-one-example.in', 'registrant' => $id, 'contacts' => []]), NixiEppException::COMMAND, 'already exists');
    eq(2302, $e->eppCode);
    ok($e->clTRID !== null && $e->svTRID !== null);
    throwsKind(fn () => $c->domain->create(['name' => 'reserved-example.in', 'registrant' => $id, 'contacts' => []]), NixiEppException::COMMAND, 'restricted by policy');
    $e = throwsKind(fn () => $c->domain->create(['name' => 'premium-x-example.in', 'registrant' => $id, 'contacts' => []]), NixiEppException::COMMAND, 'Fee extension');
    eq(2004, $e->eppCode);
    eq(1000, $c->domain->create(['name' => 'premium-x-example.in', 'registrant' => $id, 'contacts' => [], 'fee' => ['amount' => '150.50', 'currency' => 'USD']])->code);
    throwsKind(fn () => $c->domain->create(['name' => 'no-contacts-example.in', 'registrant' => $id]), NixiEppException::VALIDATION, 'contacts is required');
    $c->close();
});

test('commands: DNSSEC on create, info and update', function () {
    [, $c, $id] = flow();
    $ds = ['keyTag' => 12345, 'alg' => 13, 'digestType' => 2, 'digest' => strtolower(str_repeat('AB', 32))];
    $c->domain->create(['name' => 'signed-example.in', 'registrant' => $id, 'contacts' => ['tech' => $id], 'dsData' => [$ds]]);
    $i = $c->domain->info('signed-example.in');
    eq(1, count($i->dsData));
    eq(['keyTag' => 12345, 'alg' => 13, 'digestType' => 2, 'digest' => str_repeat('AB', 32)], $i->dsData[0]->toArray());
    $c->domain->update('signed-example.in', ['rem' => ['dsData' => 'all'], 'add' => ['dsData' => [['keyTag' => 1, 'alg' => 8, 'digestType' => 2, 'digest' => str_repeat('CD', 32)]]]]);
    eq(1, $c->domain->info('signed-example.in')->dsData[0]->keyTag);
    $c->close();
});

test('commands: delete, restore and the restore report', function () {
    [, $c, $id] = flow();
    // Inside the add grace period a delete purges the name at once (OT&E: 1000).
    $c->domain->create(['name' => 'fresh-example.in', 'registrant' => $id, 'contacts' => []]);
    eq(['addPeriod'], $c->domain->info('fresh-example.in')->rgpStatuses);
    eq(['ok', 'inactive'], $c->domain->info('fresh-example.in')->statuses, 'no name servers: inactive');
    eq(1000, $c->domain->delete('fresh-example.in')->code);
    eq(true, $c->domain->check(['fresh-example.in'])->available('fresh-example.in'));
    // In the renew grace period a delete is pending (OT&E: 1001).
    $c->domain->create(['name' => 'aged-renewed-example.in', 'registrant' => $id, 'contacts' => []]);
    $c->domain->renew('aged-renewed-example.in', (string) $c->domain->info('aged-renewed-example.in')->date->exDate, 1);
    eq(true, $c->domain->delete('aged-renewed-example.in')->pending);
    // Past every grace period a delete enters the redemption period, from which a restore brings it back.
    $c->domain->create(['name' => 'aged-oops-example.in', 'registrant' => $id, 'contacts' => []]);
    $deleted = $c->domain->delete('aged-oops-example.in');
    eq(['aged-oops-example.in', 1001], [$deleted->name, $deleted->code]);
    $i = $c->domain->info('aged-oops-example.in');
    eq(['serverUpdateProhibited', 'serverTransferProhibited', 'serverHold', 'pendingDelete', 'inactive'], $i->statuses, 'as on OT&E');
    eq(['redemptionPeriod'], $i->rgpStatuses);
    $restored = $c->domain->restore('aged-oops-example.in');
    eq('aged-oops-example.in', $restored->name);
    eq(['pendingRestore'], $restored->rgpStatuses);
    eq(null, $restored->fee);
    eq(['pendingRestore'], $c->domain->info('aged-oops-example.in')->rgpStatuses);
    $c->domain->restoreReport('aged-oops-example.in', ['preData' => 'before', 'postData' => 'after', 'delTime' => '2026-12-10T10:00:00Z', 'resTime' => '2026-12-11T10:00:00Z', 'resReason' => 'Registrant error', 'statements' => ['The information is true.']]);
    eq([], $c->domain->info('aged-oops-example.in')->rgpStatuses);
    eq(['ok', 'inactive'], $c->domain->info('aged-oops-example.in')->statuses);
    $c->close();
});

test('commands: transfers: request, query, cancel, approve, reject', function () {
    [, $c] = flow();
    throwsKind(fn () => $c->domain->transferRequest('foreign-example.in', ['authInfo' => 'Wrong-Code1']), NixiEppException::COMMAND, 'EPP 2202');
    throwsKind(fn () => $c->domain->transferRequest('foreign-example.in', []), NixiEppException::VALIDATION, 'authInfo');
    $t = $c->domain->transferRequest('foreign-example.in', ['authInfo' => 'Foreign-Auth1']);
    eq(1001, $t->code);
    eq(true, $t->pending);
    eq('pending', $t->trStatus);
    eq('example_in', $t->reID);
    eq('other_in', $t->acID);
    eq(substr((string) $t->exDate, 0, 10), $t->date->exDate);
    eq(substr((string) $t->reDate, 0, 10), $t->date->reDate);
    eq('pending', $c->domain->transferQuery('foreign-example.in')->trStatus);
    eq('clientCancelled', $c->domain->transferCancel('foreign-example.in')->trStatus);
    eq('clientApproved', $c->domain->transferApprove('incoming-example.in')->trStatus);
    $moved = $c->domain->info('incoming-example.in');
    eq('other_in', $moved->clID);
    eq(false, $moved->sponsored);
    eq(null, $moved->authInfo, 'a non-sponsor without the code gets none');
    $c->close();
});

test('commands: contacts: check, info, update, delete in use', function () {
    [, $c, $id] = flow();
    eq(false, $c->contact->check([$id, 'FREE_ID'])->available($id));
    eq(true, $c->contact->check([$id, 'FREE_ID'])->available('FREE_ID'));
    $i = $c->contact->info($id);
    eq('Asha Rao', $i->name);
    eq(['12 MG Road'], $i->street);
    eq('+91.2012345678', $i->voice);
    ok($i->authInfo !== null && strlen($i->authInfo) === 16);
    eq(substr((string) $i->crDate, 0, 10), $i->date->crDate);
    eq($id, $c->contact->update($id, ['chg' => ['email' => 'new@example.in', 'street' => ['1 New Road'], 'city' => 'Mumbai', 'cc' => 'IN', 'fax' => '']])->id);
    $i = $c->contact->info($id);
    eq('new@example.in', $i->email);
    eq('Mumbai', $i->city);
    $c->domain->create(['name' => 'uses-contact-example.in', 'registrant' => $id, 'contacts' => []]);
    throwsKind(fn () => $c->contact->delete($id), NixiEppException::COMMAND, 'EPP 2305');
    throwsKind(fn () => $c->contact->info('NOPE_ID'), NixiEppException::COMMAND, 'EPP 2303');
    $c->close();
});

test('commands: hosts: create with glue, info, update, rename, delete', function () {
    [, $c, $id] = flow(['allowDocumentationAddresses' => true]);
    $c->domain->create(['name' => 'glue-example.in', 'registrant' => $id, 'contacts' => []]);
    throwsKind(fn () => $c->host->create('ns1.glue-example.in'), NixiEppException::VALIDATION, 'glue');
    $created = $c->host->create('ns1.glue-example.in', ['203.0.113.1', '2001:DB8:0:0::1']);
    eq('ns1.glue-example.in', $created->name);
    eq(substr((string) $created->crDate, 0, 10), $created->date->crDate);
    $h = $c->host->info('ns1.glue-example.in');
    eq(['203.0.113.1', '2001:db8::1'], $h->addrs);
    $c->host->update('ns1.glue-example.in', ['add' => ['addrs' => ['203.0.113.2']], 'rem' => ['addrs' => ['203.0.113.1']], 'chg' => ['name' => 'ns2.glue-example.in']]);
    eq(['2001:db8::1', '203.0.113.2'], $c->host->info('ns2.glue-example.in')->addrs);
    eq(['ns2.glue-example.in'], $c->domain->info('glue-example.in')->hosts);
    $set = $c->host->setAddresses('ns2.glue-example.in', ['203.0.113.2', '203.0.113.3']);
    eq(['203.0.113.3'], $set->added);
    eq(['2001:db8::1'], $set->removed);
    eq([], $c->host->setAddresses('ns2.glue-example.in', ['203.0.113.3', '203.0.113.2'])->added);
    $ensure = $c->host->ensure(['ns2.glue-example.in', 'ns9.example.org']);
    eq(['ns9.example.org'], $ensure->created);
    eq(['ns2.glue-example.in'], $ensure->existing);
    $c->host->delete('ns2.glue-example.in');
    eq(true, $c->host->check(['ns2.glue-example.in'])->available('ns2.glue-example.in'));
    $c->close();
});

test('commands: poll request and ack', function () {
    [, $c] = flow();
    $m = $c->poll->request();
    eq(1301, $m->code);
    eq(2, $m->count);
    eq('42', $m->id);
    eq('Transfer requested.', $m->text);
    ok((bool) preg_match('/Z$/', (string) $m->qDate));
    eq(substr((string) $m->qDate, 0, 10), $m->date->qDate);
    eq('incoming-example.in', $m->transfer?->name);
    eq('pending', $m->transfer?->trStatus);
    eq('other_in', $m->transfer?->reID);
    contains('<domain:trStatus>pending</domain:trStatus>', (string) $m->resData);
    $a = $c->poll->ack((string) $m->id);
    eq(1, $a->count);
    eq(1000, $a->code);
    $c->poll->ack((string) $c->poll->request()->id);
    $empty = $c->poll->request();
    eq(1300, $empty->code);
    eq(null, $empty->id);
    eq(0, $empty->count);
    throwsKind(fn () => $c->poll->ack('999'), NixiEppException::COMMAND, 'EPP 2303');
    $c->close();
});

test('helpers: ensure() treats a host another worker created between check and create as existing (ours)', function () {
    [$reg, $c] = flow();
    // The check answers "available", then the create meets a host that appeared meanwhile.
    $c->host->create('ns-race.example.net');
    $reg->clearLog();
    $reg->steer([['on' => 'host:check', 'do' => 'code', 'code' => 1000], ['on' => 'host:create', 'do' => 'code', 'code' => 2302]]);
    $r = $c->host->ensure(['ns-race.example.net']);
    eq([], $r->created);
    eq(['ns-race.example.net'], $r->existing);
    eq(['host:check', 'host:create', 'host:info'], $reg->commands());
    $c->close();
});

test('helpers: ensure() does not adopt a host of another registrar after a 2302', function () {
    [$reg, $c] = flow();
    $b = new AllsWeb\NixiEpp\NixiEppClient($reg->optionsB());
    $b->connect();
    $b->host->create('ns-theirs.example.net');
    $b->close();
    $reg->steer([['on' => 'host:check', 'do' => 'code', 'code' => 1000]]);
    $e = throwsKind(fn () => $c->host->ensure(['ns-theirs.example.net']), NixiEppException::COMMAND, 'EPP 2302');
    eq(2302, $e->eppCode);
    $c->close();
});

test('helpers: setNameservers sets an exact set and creates missing hosts', function () {
    [$reg, $c, $id] = flow(['allowDocumentationAddresses' => true]);
    $c->host->create('ns1.example.net');
    $c->domain->create(['name' => 'nsset-example.in', 'registrant' => $id, 'contacts' => [], 'nameservers' => ['ns1.example.net']]);
    $r = $c->domain->setNameservers('nsset-example.in', ['NS2.example.net', ['name' => 'ns1.nsset-example.in', 'addrs' => ['203.0.113.53']]]);
    eq(['ns2.example.net', 'ns1.nsset-example.in'], $r->added);
    eq(['ns1.example.net'], $r->removed);
    eq(['ns2.example.net', 'ns1.nsset-example.in'], $r->hostsCreated);
    ok($r->changed());
    eq(['ns2.example.net', 'ns1.nsset-example.in'], $c->domain->info('nsset-example.in')->nameservers);
    $reg->clearLog();
    $again = $c->domain->setNameservers('nsset-example.in', ['ns1.nsset-example.in', 'ns2.example.net']);
    eq(false, $again->changed());
    eq(['domain:info'], $reg->commands(), 'no update when nothing changes');
    throwsKind(fn () => $c->domain->setNameservers('nsset-example.in', []), NixiEppException::VALIDATION, 'non-empty');
    $c->close();
});

test('helpers: setLock changes only when needed', function () {
    [$reg, $c, $id] = flow();
    $c->domain->create(['name' => 'lockme-example.in', 'registrant' => $id, 'contacts' => []]);
    $r = $c->domain->setLock('lockme-example.in', true);
    eq(true, $r->locked);
    eq(true, $r->changed);
    ok($c->domain->info('lockme-example.in')->hasStatus('clientTransferProhibited'));
    $reg->clearLog();
    eq(false, $c->domain->setLock('lockme-example.in', true)->changed);
    eq(['domain:info'], $reg->commands());
    eq(true, $c->domain->setLock('lockme-example.in', false)->changed);
    eq(['ok', 'inactive'], $c->domain->info('lockme-example.in')->statuses);
    $c->close();
});

test('helpers: getAuthCode and resetAuthCode', function () {
    [, $c, $id] = flow();
    $created = $c->domain->create(['name' => 'code-example.in', 'registrant' => $id, 'contacts' => []]);
    $got = $c->domain->getAuthCode('code-example.in');
    eq($created->authInfo, $got->authInfo);
    eq(true, $got->sponsored);
    $foreign = $c->domain->getAuthCode('foreign-example.in');
    eq(null, $foreign->authInfo, 'another sponsor: no code');
    eq(false, $foreign->sponsored);
    $reset = $c->domain->resetAuthCode('code-example.in');
    ok($reset->authInfo !== $created->authInfo && strlen($reset->authInfo) === 16);
    eq($reset->authInfo, $c->domain->getAuthCode('code-example.in')->authInfo);
    eq('Chosen-Code-1', $c->domain->resetAuthCode('code-example.in', 'Chosen-Code-1')->authInfo);
    foreach ([$reset, $got, $created, $c->domain->info('code-example.in')] as $object) {
        ob_start();
        var_dump($object);
        $dump = (string) ob_get_clean();
        notContains($reset->authInfo, $dump);
        notContains($created->authInfo, $dump);
    }
    $c->close();
});

test('helpers: setContacts changes the roles given, in one update', function () {
    [$reg, $c, $id] = flow();
    $other = $c->contact->create(['name' => 'Ravi Kumar', 'street' => ['5 Park St'], 'city' => 'Kolkata', 'cc' => 'IN', 'voice' => '+91.3312345678', 'email' => 'ravi@example.in'])->id;
    ok((bool) preg_match('/^[a-z0-9]{12}$/', $other), 'generated id without a prefix, in the lower case the registry answers');
    $c->domain->create(['name' => 'roles-example.in', 'registrant' => $id, 'contacts' => ['admin' => $id, 'tech' => $id, 'billing' => $id]]);
    $reg->clearLog();
    $r = $c->domain->setContacts('roles-example.in', ['registrant' => $other, 'tech' => $other, 'admin' => $id]);
    eq(['registrant', 'tech'], $r->changed);
    eq(['domain:info', 'domain:update'], $reg->commands());
    $i = $c->domain->info('roles-example.in');
    eq($other, $i->registrant);
    eq($other, $i->contacts['tech'] ?? null);
    eq($id, $i->contacts['admin'] ?? null);
    eq([], $c->domain->setContacts('roles-example.in', ['tech' => $other])->changed);
    $c->close();
});

test('helpers: every contact of a role is read, and setContacts sets the exact set', function () {
    [$reg, $c, $id] = flow();
    $x = $c->contact->create(['name' => 'Second Tech', 'street' => ['1 Lane'], 'city' => 'Pune', 'cc' => 'IN', 'voice' => '+91.2011111111', 'email' => 'x@example.in'])->id;
    $y = $c->contact->create(['name' => 'Third Tech', 'street' => ['2 Lane'], 'city' => 'Pune', 'cc' => 'IN', 'voice' => '+91.2022222222', 'email' => 'y@example.in'])->id;
    $c->domain->create(['name' => 'many-example.in', 'registrant' => $id, 'contacts' => ['tech' => [$id, $x], 'admin' => $id]]);
    $techs = static fn ($info): array => array_values(array_map(static fn (array $c): string => $c['id'], array_filter($info->contactList, static fn (array $c): bool => $c['type'] === 'tech')));
    $i = $c->domain->info('many-example.in');
    eq([$id, $x], $techs($i), 'contactList holds every tech contact');
    eq($id, $i->contacts['tech'] ?? null, 'contacts holds the first of each role, as in the Node.js library');
    $r = $c->domain->setContacts('many-example.in', ['tech' => [$x, $y]]);
    eq(['tech'], $r->changed);
    eq([$x, $y], $techs($c->domain->info('many-example.in')));
    $update = array_values(array_filter($reg->log(), static fn ($e) => $e['command'] === 'domain:update'));
    $last = end($update)['xml'];
    contains('<domain:rem><domain:contact type="tech">' . $id . '</domain:contact></domain:rem>', $last);
    contains('<domain:add><domain:contact type="tech">' . $y . '</domain:contact></domain:add>', $last);
    eq([], $c->domain->setContacts('many-example.in', ['tech' => [$y, $x]])->changed, 'same set, other order');
    $c->close();
});

test('commands: contact ids come from contactIdPrefix when none is given', function () {
    $reg = new Registry();
    $c = $reg->client(['contactIdPrefix' => 'acme']);
    $c->connect();
    $r = $c->contact->create(['name' => 'Asha Rao', 'street' => ['12 MG Road'], 'city' => 'Pune', 'cc' => 'IN', 'voice' => '+91.2012345678', 'email' => 'asha@example.in']);
    ok((bool) preg_match('/^acme_[a-z0-9]{10}$/', $r->id), $r->id . ' (the registry answers in lower case)');
    contains('<contact:id>ACME_', $reg->log()[1]['xml'] ?? '', 'sent as generated');
    eq(false, $c->contact->check([$r->id])->available($r->id));
    $c->close();
    throwsKind(fn () => $reg->client(['contactIdPrefix' => 'too_long_x']), NixiEppException::CONFIG, 'contactIdPrefix');
});

test('helpers: setNameservers sends only the real changes when the domain already has name servers (OT&E S06.1)', function () {
    [$reg, $c, $id] = flow();
    $c->host->ensure(['ns1.example.net', 'ns2.example.net', 'ns3.example.net']);
    $c->domain->create(['name' => 'ns-keep-example.in', 'registrant' => $id, 'contacts' => [], 'nameservers' => ['ns1.example.net', 'ns2.example.net']]);
    $reg->clearLog();
    $r = $c->domain->setNameservers('ns-keep-example.in', ['NS1.Example.NET.', 'ns3.example.net']);
    eq(['ns3.example.net'], $r->added);
    eq(['ns2.example.net'], $r->removed);
    $update = array_values(array_filter($reg->log(), static fn ($e) => $e['command'] === 'domain:update'));
    eq(1, count($update));
    $xml = $update[0]['xml'];
    contains('<domain:add><domain:ns><domain:hostObj>ns3.example.net</domain:hostObj></domain:ns></domain:add>', $xml);
    contains('<domain:rem><domain:ns><domain:hostObj>ns2.example.net</domain:hostObj></domain:ns></domain:rem>', $xml);
    notContains('<domain:hostObj>ns1.example.net</domain:hostObj>', $xml, 'a name server already there is not added again');
    eq(['ns1.example.net', 'ns3.example.net'], $c->domain->info('ns-keep-example.in')->nameservers);
    $c->close();
});

test('commands: adding a name server the domain already has is the registry\'s 2302 #31016', function () {
    [, $c, $id] = flow();
    $c->host->ensure(['ns1.example.net']);
    $c->domain->create(['name' => 'ns-dup-example.in', 'registrant' => $id, 'contacts' => [], 'nameservers' => ['ns1.example.net']]);
    $e = throwsKind(fn () => $c->domain->update('ns-dup-example.in', ['add' => ['nameservers' => ['ns1.example.net']]]), NixiEppException::COMMAND, '#31016 - domain - host association already exists');
    eq(2302, $e->eppCode);
    eq(['#31016 - domain - host association already exists'], $e->reasons);
    $c->close();
});

test('commands: an echoed name the registry garbled (UTF-8 read as Latin-1) is never trusted', function () {
    [$reg, $c, $id] = flow();
    $c->domain->create(['name' => 'xn--11b5bs3a9aj6g.xn--h2brj9c', 'registrant' => $id, 'contacts' => [], 'idnTable' => 'hi']);
    $reg->steer([['on' => 'domain:info', 'do' => 'mojibake']]);
    $i = $c->domain->info('xn--11b5bs3a9aj6g.xn--h2brj9c');
    eq('xn--11b5bs3a9aj6g.xn--h2brj9c', $i->name);
    eq('परीक्षा.भारत', $i->uname);
    // A refusal that quotes the garbled U-label is an ordinary command error.
    $e = throwsKind(fn () => $c->domain->create(['name' => 'xn--11b5bs3a9aj6gwj.xn--h2brj9c', 'registrant' => $id, 'contacts' => [], 'idnTable' => 'hi']), NixiEppException::COMMAND, 'invalid idn');
    eq(2004, $e->eppCode);
    contains('à¤', $e->getMessage(), 'the reason is passed on as the registry wrote it');
    $c->close();
});

test('commands: an IDN refused by the registry is sent (not refused locally), and the error points to the IDN FAQ', function () {
    [$reg, $c, $id] = flow();
    $faq = 'https://github.com/allswebtech/nixi-epp-php#can-i-register-internationalised-idn-names';
    $reg->clearLog();
    // OT&E run 2: under .in, without the idn extension: 2004 "idn_table required for idn".
    $e = throwsKind(fn () => $c->domain->create(['name' => 'xn--11b5bs3a9aj6g.in', 'registrant' => $id, 'contacts' => []]), NixiEppException::COMMAND, 'idn_table required for idn');
    eq(2004, $e->eppCode);
    contains($faq, $e->getMessage());
    eq(['idn_table required for idn'], $e->reasons, 'the reasons stay the registry\'s own');
    eq(['domain:create'], $reg->commands(), 'the command was sent: another table may exist');
    // With the table hi: 2004 "idn table hin_deva invalid for this tld".
    $e = throwsKind(fn () => $c->domain->create(['name' => 'xn--11b5bs3a9aj6g.in', 'registrant' => $id, 'contacts' => [], 'idnTable' => 'hi']), NixiEppException::COMMAND, 'hin_deva invalid for this tld');
    contains($faq, $e->getMessage());
    // An ordinary 2004 on an ASCII name gets no IDN hint.
    $e = throwsKind(fn () => $c->domain->create(['name' => 'premium-plain-example.in', 'registrant' => $id, 'contacts' => []]), NixiEppException::COMMAND, 'EPP 2004');
    notContains($faq, $e->getMessage());
    $c->close();
});
