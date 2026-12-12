<?php

declare(strict_types=1);

use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\NixiEppException;
use AllsWeb\NixiEpp\Tests\Support\Registry;

/** A fresh registry and a connected client with one contact, for a self-contained flow. @return array{Registry, NixiEppClient, string} */
function flow(): array
{
    static $alive = [];
    $reg = new Registry();
    $alive[] = $reg; // the fake registry stops when its object goes away
    $c = $reg->client();
    $c->connect();
    $id = NixiEppClient::generateContactId('T');
    $c->contact->create(['id' => $id, 'name' => 'Asha Rao', 'street' => '12 MG Road', 'city' => 'Pune', 'cc' => 'IN', 'voice' => '+91.2012345678', 'email' => 'asha@example.in']);
    return [$reg, $c, $id];
}

test('commands: domain check, with and without fees', function () {
    [, $c] = flow();
    $r = $c->domain->check(['free.in', 'reserved.in', 'FOREIGN.in']);
    eq(1000, $r->code);
    eq(true, $r->available('free.in'));
    eq(false, $r->available('reserved.in'));
    eq('Reserved', $r->item('reserved.in')?->reason);
    eq(false, $r->available('foreign.in'));
    eq(null, $r->available('never-asked.in'));
    $f = $c->domain->check(['free.in', 'premium-name.in'], ['fee' => ['command' => 'create', 'years' => 1]]);
    $quote = $f->item('free.in')?->fee;
    ok($quote !== null);
    eq('create', $quote->command);
    eq('USD', $quote->currency);
    eq(1, $quote->years);
    eq('9.99', $quote->total);
    $premium = $f->item('premium-name.in')?->fee;
    eq('150.50', $premium?->total);
    eq('premium', $premium?->feeClass);
    eq(2, count($premium?->fees ?? []));
    eq(false, $premium?->fees[1]->refundable);
    eq('P5D', $premium?->fees[0]->gracePeriod);
    $c->close();
});

test('commands: domain create, info, renew with curExpDate, dates in UTC', function () {
    [, $c, $id] = flow();
    $c->host->create('ns1.example.net');
    $c->host->create('ns2.example.net');
    $r = $c->domain->create(['name' => 'Life.in', 'years' => 2, 'registrant' => $id, 'contacts' => ['admin' => $id, 'tech' => $id], 'nameservers' => ['ns1.example.net', 'NS2.example.net']]);
    eq('life.in', $r->name);
    eq(16, strlen($r->authInfo), 'a generated auth code is returned');
    ok((bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', (string) $r->exDate), (string) $r->exDate);
    eq(substr((string) $r->exDate, 0, 10), $r->expiryDate);
    eq(false, $r->pending);
    $i = $c->domain->info('life.in');
    eq(['ns1.example.net', 'ns2.example.net'], $i->nameservers);
    eq(['admin' => [$id], 'tech' => [$id]], $i->contacts);
    eq($id, $i->registrant);
    eq('example_in', $i->clID);
    eq($r->authInfo, $i->authInfo);
    eq(['ok'], $i->statuses);
    $renewed = $c->domain->renew('life.in', (string) $i->expiryDate, 3);
    eq((int) substr((string) $i->expiryDate, 0, 4) + 3, (int) substr((string) $renewed->expiryDate, 0, 4));
    // A retried renew with the old curExpDate is refused by the registry: it cannot charge twice.
    $e = throwsKind(fn () => $c->domain->renew('life.in', (string) $i->expiryDate, 3), NixiEppException::COMMAND, 'EPP 2306');
    eq(false, $e->retryable);
    $c->close();
});

test('commands: pending create (1001) and errors with registry reasons', function () {
    [, $c, $id] = flow();
    eq(true, $c->domain->create(['name' => 'pending-one.in', 'registrant' => $id])->pending);
    $e = throwsKind(fn () => $c->domain->create(['name' => 'pending-one.in', 'registrant' => $id]), NixiEppException::COMMAND, 'already exists');
    eq(2302, $e->eppCode);
    ok($e->clTRID !== null && $e->svTRID !== null);
    throwsKind(fn () => $c->domain->create(['name' => 'reserved.in', 'registrant' => $id]), NixiEppException::COMMAND, 'restricted by policy');
    $e = throwsKind(fn () => $c->domain->create(['name' => 'premium-x.in', 'registrant' => $id]), NixiEppException::COMMAND, 'Fee extension');
    eq(2004, $e->eppCode);
    eq(true, $c->domain->create(['name' => 'premium-x.in', 'registrant' => $id, 'fee' => ['amount' => '150.50', 'currency' => 'USD']])->code === 1000);
    $c->close();
});

test('commands: DNSSEC on create, info and update', function () {
    [, $c, $id] = flow();
    $ds = ['keyTag' => 12345, 'alg' => 13, 'digestType' => 2, 'digest' => strtolower(str_repeat('AB', 32))];
    $c->domain->create(['name' => 'signed.in', 'registrant' => $id, 'dsData' => [$ds]]);
    $i = $c->domain->info('signed.in');
    eq(1, count($i->dsData));
    eq(['keyTag' => 12345, 'alg' => 13, 'digestType' => 2, 'digest' => str_repeat('AB', 32)], $i->dsData[0]->toArray());
    $c->domain->update('signed.in', ['rem' => ['dsData' => 'all'], 'add' => ['dsData' => [['keyTag' => 1, 'alg' => 8, 'digestType' => 2, 'digest' => str_repeat('CD', 32)]]]]);
    eq(1, $c->domain->info('signed.in')->dsData[0]->keyTag);
    $c->close();
});

test('commands: delete, restore and the restore report', function () {
    [, $c, $id] = flow();
    $c->domain->create(['name' => 'oops.in', 'registrant' => $id]);
    $c->domain->delete('oops.in');
    $i = $c->domain->info('oops.in');
    eq(['pendingDelete'], $i->statuses);
    eq(['redemptionPeriod'], $i->rgpStatuses);
    $c->domain->restore('oops.in');
    eq(['pendingRestore'], $c->domain->info('oops.in')->rgpStatuses);
    $c->domain->restoreReport('oops.in', ['preData' => 'before', 'postData' => 'after', 'delTime' => '2026-12-10T10:00:00Z', 'resTime' => '2026-12-11T10:00:00Z', 'resReason' => 'Registrant error', 'statements' => ['The information is true.']]);
    eq([], $c->domain->info('oops.in')->rgpStatuses);
    $c->close();
});

test('commands: transfers: request, query, cancel, approve, reject', function () {
    [, $c] = flow();
    throwsKind(fn () => $c->domain->transferRequest('foreign.in', 'Wrong-Code1'), NixiEppException::COMMAND, 'EPP 2202');
    $t = $c->domain->transferRequest('foreign.in', 'Foreign-Auth1');
    eq(1001, $t->code);
    eq(true, $t->pending);
    eq('pending', $t->trStatus);
    eq('example_in', $t->reID);
    eq('other_in', $t->acID);
    eq(substr((string) $t->exDate, 0, 10), $t->expiryDate);
    eq('pending', $c->domain->transferQuery('foreign.in')->trStatus);
    eq('clientCancelled', $c->domain->transferCancel('foreign.in')->trStatus);
    eq('clientApproved', $c->domain->transferApprove('incoming.in')->trStatus);
    eq('other_in', $c->domain->info('incoming.in', ['authInfo' => 'Incoming-Auth1'])->clID);
    $c->close();
});

test('commands: contacts: check, info, update, delete in use', function () {
    [, $c, $id] = flow();
    eq(false, $c->contact->check([$id, 'FREE_ID'])->available($id));
    eq(true, $c->contact->check([$id, 'FREE_ID'])->available('FREE_ID'));
    $i = $c->contact->info($id);
    eq('Asha Rao', $i->name);
    eq(['12 MG Road'], $i->street);
    eq('int', $i->postalType);
    eq('+91.2012345678', $i->voice);
    ok($i->authInfo !== null && strlen($i->authInfo) === 16);
    $c->contact->update($id, ['chg' => ['email' => 'new@example.in', 'street' => ['1 New Road'], 'city' => 'Mumbai', 'cc' => 'IN']]);
    $i = $c->contact->info($id);
    eq('new@example.in', $i->email);
    eq('Mumbai', $i->city);
    $c->domain->create(['name' => 'uses-contact.in', 'registrant' => $id]);
    throwsKind(fn () => $c->contact->delete($id), NixiEppException::COMMAND, 'EPP 2305');
    throwsKind(fn () => $c->contact->info('NOPE_ID'), NixiEppException::COMMAND, 'EPP 2303');
    $c->close();
});

test('commands: hosts: create with glue, info, update, rename, delete', function () {
    [, $c, $id] = flow();
    $c->domain->create(['name' => 'glue.in', 'registrant' => $id]);
    throwsKind(fn () => $c->host->create('ns1.glue.in'), NixiEppException::COMMAND, 'EPP 2003');
    eq('ns1.glue.in', $c->host->create('ns1.glue.in', ['192.0.2.1', '2001:DB8::1'])->name);
    $h = $c->host->info('ns1.glue.in');
    eq(['192.0.2.1', '2001:db8::1'], $h->addresses);
    $c->host->update('ns1.glue.in', ['add' => ['addresses' => ['192.0.2.2']], 'rem' => ['addresses' => ['192.0.2.1']], 'chg' => ['name' => 'ns2.glue.in']]);
    eq(['2001:db8::1', '192.0.2.2'], $c->host->info('ns2.glue.in')->addresses);
    eq(['ns2.glue.in'], $c->domain->info('glue.in')->hosts);
    $c->host->delete('ns2.glue.in');
    eq(true, $c->host->check(['ns2.glue.in'])->available('ns2.glue.in'));
    $c->close();
});

test('commands: poll request and ack', function () {
    [, $c] = flow();
    $m = $c->poll->request();
    eq(1301, $m->code);
    eq(2, $m->count);
    eq('42', $m->id);
    eq('Transfer requested.', $m->text);
    ok((bool) preg_match('/Z$/', (string) $m->date));
    contains('<domain:trStatus>pending</domain:trStatus>', (string) $m->resData);
    $a = $c->poll->ack((string) $m->id);
    eq(1, $a->count);
    $c->poll->ack((string) $c->poll->request()->id);
    $empty = $c->poll->request();
    eq(1300, $empty->code);
    eq(null, $empty->id);
    eq(0, $empty->count);
    throwsKind(fn () => $c->poll->ack('999'), NixiEppException::COMMAND, 'EPP 2303');
    $c->close();
});

test('helpers: setNameservers sets an exact set and creates missing hosts', function () {
    [$reg, $c, $id] = flow();
    $c->host->create('ns1.example.net');
    $c->domain->create(['name' => 'nsset.in', 'registrant' => $id, 'nameservers' => ['ns1.example.net']]);
    $r = $c->domain->setNameservers('nsset.in', ['NS2.example.net', ['name' => 'ns1.nsset.in', 'addresses' => ['192.0.2.53']]]);
    eq(['ns2.example.net', 'ns1.nsset.in'], $r->added);
    eq(['ns1.example.net'], $r->removed);
    eq(['ns2.example.net', 'ns1.nsset.in'], $r->hostsCreated);
    ok($r->changed());
    eq(['ns2.example.net', 'ns1.nsset.in'], $c->domain->info('nsset.in')->nameservers);
    $reg->clearLog();
    $again = $c->domain->setNameservers('nsset.in', ['ns1.nsset.in', 'ns2.example.net']);
    eq(false, $again->changed());
    eq(['domain:info'], $reg->commands(), 'no update when nothing changes');
    throwsKind(fn () => $c->domain->setNameservers('nsset.in', []), NixiEppException::VALIDATION, 'non-empty');
    $c->close();
});

test('helpers: setLock changes only when needed', function () {
    [$reg, $c, $id] = flow();
    $c->domain->create(['name' => 'lockme.in', 'registrant' => $id]);
    $r = $c->domain->setLock('lockme.in', true);
    eq(true, $r->locked);
    eq(true, $r->changed);
    ok($c->domain->info('lockme.in')->hasStatus('clientTransferProhibited'));
    $reg->clearLog();
    eq(false, $c->domain->setLock('lockme.in', true)->changed);
    eq(['domain:info'], $reg->commands());
    eq(true, $c->domain->setLock('lockme.in', false)->changed);
    eq(['ok'], $c->domain->info('lockme.in')->statuses);
    $c->close();
});

test('helpers: getAuthCode and resetAuthCode', function () {
    [, $c, $id] = flow();
    $created = $c->domain->create(['name' => 'code.in', 'registrant' => $id]);
    eq($created->authInfo, $c->domain->getAuthCode('code.in')->authCode);
    eq(null, $c->domain->getAuthCode('foreign.in')->authCode, 'another sponsor: no code');
    $reset = $c->domain->resetAuthCode('code.in');
    ok($reset->authCode !== $created->authInfo && strlen((string) $reset->authCode) === 16);
    eq($reset->authCode, $c->domain->getAuthCode('code.in')->authCode);
    eq('Chosen-Code-1', $c->domain->resetAuthCode('code.in', 'Chosen-Code-1')->authCode);
    ob_start();
    var_dump($reset);
    notContains((string) $reset->authCode, (string) ob_get_clean());
    $c->close();
});

test('helpers: setContacts changes the roles given, in one update', function () {
    [$reg, $c, $id] = flow();
    $other = NixiEppClient::generateContactId('T');
    $c->contact->create(['id' => $other, 'name' => 'Ravi Kumar', 'street' => ['5 Park St'], 'city' => 'Kolkata', 'cc' => 'IN', 'voice' => '+91.3312345678', 'email' => 'ravi@example.in']);
    $c->domain->create(['name' => 'roles.in', 'registrant' => $id, 'contacts' => ['admin' => $id, 'tech' => $id, 'billing' => $id]]);
    $reg->clearLog();
    $r = $c->domain->setContacts('roles.in', ['registrant' => $other, 'tech' => $other, 'admin' => $id]);
    eq(['registrant', 'tech'], $r->changed);
    eq(['domain:info', 'domain:update'], $reg->commands());
    $i = $c->domain->info('roles.in');
    eq($other, $i->registrant);
    eq([$other], $i->contacts['tech'] ?? []);
    eq([$id], $i->contacts['admin'] ?? []);
    eq([], $c->domain->setContacts('roles.in', ['tech' => $other])->changed);
    $c->close();
});
