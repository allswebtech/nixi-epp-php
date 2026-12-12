# NIXI EPP client for PHP

**An EPP client library for accredited registrars of the .IN Registry: check, register, renew, transfer and manage `.in` domains from PHP.**

[![CI](https://github.com/allswebtech/nixi-epp-php/actions/workflows/ci.yml/badge.svg)](https://github.com/allswebtech/nixi-epp-php/actions/workflows/ci.yml)
[![Packagist version](https://img.shields.io/packagist/v/allsweb/nixi-epp)](https://packagist.org/packages/allsweb/nixi-epp)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP 8.1+](https://img.shields.io/badge/php-%3E%3D8.1-777bb4.svg)](composer.json)

`allsweb/nixi-epp` speaks EPP (RFC 5730–5734) to the .IN Registry (NIXI, the National Internet Exchange
of India), the registry for `.in` domains, whose EPP platform is operated by Tucows Registry Services
(TRS). It handles the mutual TLS connection, the login, every domain, contact and host command, DNSSEC,
restores, fees and the message queue, and it checks your certificate and your input before anything is
sent. It has no dependencies besides PHP's own `openssl` and `dom` extensions.

**Also known as:** .IN Registry EPP client, inregistry EPP, IN Registry EPP, NIXI registry EPP,
Tucows Registry (tucowsregistry, TRS) EPP client for `.in` domains.

> **Unofficial.** This library is written and maintained by AllsWeb. It is not affiliated with or
> endorsed by NIXI, the .IN Registry or Tucows.

A Node.js library with the same API: [nixi-epp for Node.js](https://github.com/allswebtech/nixi-epp-node).

## Contents

- [Features](#features)
- [Requirements](#requirements)
- [Install](#install)
- [Quick start](#quick-start)
- [Step by step from zero](#step-by-step-from-zero)
- [Usage](#usage)
- [Errors](#errors)
- [Troubleshooting](#troubleshooting)
- [Security notes](#security-notes)
- [Performance](#performance)
- [OT&E live suite](#ote-live-suite)
- [FAQ](#faq)
- [Related](#related)
- [Contributing](#contributing) and [License](#license)

## Features

- **Every command**: domain check, info, create, renew, update, delete, transfer (request, query, approve,
  reject, cancel), restore and the restore report; contact and host check, info, create, update, delete;
  poll request and ack; hello.
- **Extensions the registry offers**: DNSSEC (`secDNS-1.1`), redemption grace period (`rgp-1.0`), fees
  (`fee-0.7`) and internationalised names (`idn-1.0`). Login asks only for the extensions the greeting
  offers.
- **Helpers for daily work**: set the name servers to an exact list (missing host objects are created
  first), lock or unlock a domain, get or reset an auth code, set contacts by role, make sure hosts exist,
  set a host's addresses, and a `health()` check with timings.
- **Safe by default**: the registry's certificate is always verified (TLS 1.2 or newer, SNI, host name
  check, bundled TRS roots), and there is no switch to turn that off. Your certificate and key are checked
  offline before connecting. Every command carries a `clTRID` that is checked on every answer; after a
  timeout, a broken frame, or a wrong or missing `clTRID`, the session sends nothing more. A session the
  registry has closed (30 seconds idle) is noticed before a command is written into it.
- **Checks before sending**: domain names (two or three labels ending in `.in` or `.भारत`;
  internationalised names converted to their `xn--` form), contact ids, `+CC.NUMBER` phones, ASCII-only
  postal addresses, auth codes, real calendar dates, periods of 1 to 10 years, name server addresses
  (public unicast only) and glue for hosts inside `.in`. A mistake costs no registry round trip.
- **No secrets in logs or errors**: passwords and auth codes are masked at any depth, even when the
  registry quotes them back.
- **Small and fast**: zero dependencies; the package is 59 files and about 90 KB zipped, this README
  included; about 2 ms to load; one login for any number of commands.
- **Tested offline**: 120 tests against a fake registry over real mutual TLS, every command validated
  against the IETF XML schemas, PHPStan at its strictest level, PHP 8.1 to 8.6. An opt-in
  [OT&E live suite](#ote-live-suite) runs the same scenarios against your own OT&E account.

## Requirements

- PHP 8.1 or newer, with the `openssl`, `dom` and `libxml` extensions (all three are on by default in
  most PHP builds).
- Optional: the `intl` extension, only to pass internationalised names (`भारत.in`) in Unicode. Without
  it, pass their `xn--` form; a Unicode name is then refused with a message that says so. Results show
  the Unicode form (`uname`) with or without it.
- A registrar account at the .IN Registry, with EPP access, a client certificate from the registry
  console, and the server's IP address whitelisted there.
- Outbound TCP port 700.

## Install

```bash
composer require allsweb/nixi-epp
```

## Quick start

```php
<?php
require 'vendor/autoload.php';

use AllsWeb\NixiEpp\NixiEppClient;

$client = new NixiEppClient([
    'environment' => 'ote',                        // 'production' when you go live
    'clientId'    => 'example_in',                 // your registrar login
    'password'    => getenv('NIXI_EPP_PASSWORD'),
    'certificate' => '/etc/nixi-epp/client.crt',   // the certificate the registry console issued
    'privateKey'  => '/etc/nixi-epp/client.key',   // the key you made the CSR with
]);

$result = $client->withSession(fn (NixiEppClient $c) => $c->domain->check(['example.in', 'example.co.in']));
foreach ($result->domains as $d) {
    echo $d->name, ': ', $d->available ? 'available' : 'taken', PHP_EOL;
}
```

`withSession()` connects, logs in, runs your function and logs out, even when the function throws.

## Step by step from zero

### 1. Get accredited and open the registry console

Your company must be an accredited .IN registrar. The registry then gives you two things: a login for
the **registry console** (the web interface) and an **EPP client ID and password** for each environment,
OT&E (the test system) and production. The client ID is what this library calls `clientId`.

### 2. Make an RSA 4096 key and a CSR

Run this on the server that will connect to the registry, so the private key never leaves it:

```bash
mkdir -p /etc/nixi-epp && cd /etc/nixi-epp
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:4096 -out client.key
chmod 600 client.key
openssl req -new -sha256 -key client.key -subj "/CN=example_in" -out client.csr
```

The console sets the certificate's subject itself, so the `-subj` value only saves you the prompts.
The console accepts RSA keys of 4096 bits or more, signed with SHA-256. To check the CSR:

```bash
openssl req -in client.csr -noout -text | grep -E "Public-Key|Signature Algorithm"
```

You should see `Public-Key: (4096 bit)` and `sha256WithRSAEncryption`.

### 3. Upload the CSR in the console

In the registry console open **EPP Certificates**, choose **New**, and upload `client.csr` (the CSR,
never the key). The console signs it and offers four downloads:

| Download | What it is | Use it as |
|---|---|---|
| Certificate (leaf) | your client certificate | **`certificate`** |
| Full chain | your certificate followed by its CA | `certificate` also works |
| Server CA chain | the CAs of the registry's server certificate | not needed: the library bundles the current root. Pass it as `caFile` only if the registry tells you its server CA changed |
| Client CA | the CA that signs client certificates | not needed. Never use it as `caFile` |

Save the certificate as `/etc/nixi-epp/client.crt`. Then check that it matches your key, before any
connection:

```php
$report = NixiEppClient::checkCredentials([
    'environment' => 'ote',
    'clientId'    => 'example_in',
    'certificate' => '/etc/nixi-epp/client.crt',
    'privateKey'  => '/etc/nixi-epp/client.key',
]);
print_r($report->problems);   // empty when all is well
print_r($report->warnings);   // e.g. fewer than 30 days left
echo $report->subject, ' until ', $report->notAfter, PHP_EOL;
```

### 4. Whitelist your server's IP address

The registry only accepts connections from whitelisted IP addresses. Find your server's public outbound
address (`curl -4 https://ifconfig.me` from that server, for example `203.0.113.10`) and add it in the
registry console for the environment you will use. Until then, connections time out.

### 5. Connect to OT&E first

OT&E (`epp.ote.nixiregistry.in:700`) is the registry's test system: commands work as in production but
nothing is real. Make a small script:

```php
<?php
require 'vendor/autoload.php';

use AllsWeb\NixiEpp\NixiEppClient;

$client = new NixiEppClient([
    'environment' => 'ote',
    'clientId'    => 'example_in',
    'password'    => getenv('NIXI_EPP_PASSWORD'),
    'certificate' => '/etc/nixi-epp/client.crt',
    'privateKey'  => '/etc/nixi-epp/client.key',
]);

$greeting = $client->connect();          // TLS, greeting, login
echo $greeting->serverId, PHP_EOL;       // the registry's server name
print_r($greeting->extURIs);             // secDNS-1.1, rgp-1.0, fee-0.7, ...
$client->hello();                        // a round trip that changes nothing
$client->close();                        // logout, then close
```

```bash
NIXI_EPP_PASSWORD='your-ote-password' php first-connect.php
```

If it prints the server name, your certificate, key, password and whitelist are all right. If not, see
[Troubleshooting](#troubleshooting). Then try the commands under [Usage](#usage) on OT&E.

### 6. Go to production

Production has its own password, certificate and whitelist. Make a key and CSR for production
(steps 2 and 3 in the production console), whitelist the production server's IP, and change one option:
`'environment' => 'production'` (the library then connects to `epp.nixiregistry.in:700`).

## Usage

Create one client per session and reuse it for many commands: the login happens once.

### Options

```php
$client = new NixiEppClient([
    'environment'     => 'production',   // or 'ote': picks the host and the bundled server CA
    'clientId'        => 'example_in',
    'password'        => getenv('NIXI_EPP_PASSWORD'),   // 6 to 16 characters
    'certificate'     => '/etc/nixi-epp/client.crt',    // a path or a PEM string; leaf, leaf + chain or full chain
    'privateKey'      => '/etc/nixi-epp/client.key',    // a path or a PEM string
    'passphrase'      => null,           // only for an encrypted key, for example getenv('NIXI_EPP_KEY_PASS')
    'caFile'          => null,           // only to override the bundled server root
    'timeouts'        => ['connect' => 10, 'read' => 30],   // seconds
    'logger'          => fn (array $event) => error_log(json_encode($event)),
    'clTRIDPrefix'    => 'EXAMPLE',      // starts every clTRID (default NIXI)
    'contactIdPrefix' => 'EXAMPLE',      // starts the ids contact->create() generates
]);
```

`host` and `port` exist for tests; a `host` override never uses the bundled CA, so it needs `caFile`.
`allowDocumentationAddresses` (test-only, default `false`) lets documentation addresses (RFC 5737,
RFC 3849) through as glue; it is refused without a `host` override, because the .IN Registry refuses
them.
Creating a client opens nothing; a wrong option throws a `config` error at once.

### Session

```php
$greeting = $client->connect();   // Greeting: serverId, serverDate, objURIs, extURIs
$client->hello();                 // keeps an idle session alive (the registry ends it after 30 s; 30.1 s on OT&E)
$client->changePassword('New-Pass-2027');   // Result: logs in again with <newPW>; store the new password
$client->isConnected();           // true while logged in, in step, and not closed by the registry
$client->close();                 // logout when in step, then close; safe to call twice

$value = $client->withSession(function (NixiEppClient $c) {
    return $c->domain->info('example.in');
});

$health = $client->health();      // HealthReport: greeting, loginCode, connectMs, loginMs, helloMs, totalMs
```

`health()` connects when needed and closes again a session it opened, so it suits a monitoring check.

`changePassword()` refuses the current password and keeps the session open. When it ends in a
`timeout`, `transport` or `protocol` error, the registry may or may not have changed the password: if
the old one is refused at the next `connect()`, the new one is in force.

One client is one session, used by one caller at a time. `withSession()` cannot be nested, and a command
sent from inside another command (for example from your logger) is refused with a `config` error
instead of being mixed into the session. Use one client per worker, or one per parallel job.

### Domains

```php
// Check, optionally with prices from the fee extension (sent five names per command)
$r = $client->domain->check(['example.in', 'example.co.in']);
$r->available('example.in');                 // true, false, or null when not answered
$r = $client->domain->check(['example.in'], ['fee' => ['command' => 'create', 'years' => 1]]);
echo $r->domains[0]->fee?->total, ' ', $r->domains[0]->fee?->currency;   // "500.00 INR" (strings, never floats); ->class "standard"

// Info: options 'hosts' => 'all' (default), 'del', 'sub' or 'none', and 'authInfo' for a domain of another registrar
$d = $client->domain->info('example.in');
$d->statuses;           // ['ok'] or ['clientTransferProhibited', ...]
$d->contacts;           // ['admin' => 'example_7k2q9zbd', 'tech' => ..., 'billing' => ...]: the first of each role
$d->contactList;        // [['type' => 'tech', 'id' => '...'], ...]: every contact, when a role holds more than one
$d->uname;              // the name in Unicode ('उदाहरण.भारत' for xn--p1b6ci4b4b3a.xn--h2brj9c); $d->idnTable from idn-1.0
$d->nameservers;        // ['ns1.example.net', 'ns2.example.net']
$d->exDate;             // '2027-12-12T08:30:00.000Z' (ISO 8601, UTC)
$d->date->exDate;       // '2027-12-12' (the UTC day: what renew() takes)
$d->sponsored;          // true when you are the sponsoring registrar
$d->authInfo;           // the auth code (sponsor only)

// Create
$created = $client->domain->create([
    'name'        => 'example.co.in',
    'years'       => 1,                                  // 1 to 10
    'registrant'  => 'EXAMPLE_7K2Q9ZBD',
    'contacts'    => ['admin' => 'EXAMPLE_7K2Q9ZBD', 'tech' => 'EXAMPLE_7K2Q9ZBD', 'billing' => 'EXAMPLE_7K2Q9ZBD'],
    'nameservers' => ['ns1.example.net', 'ns2.example.net'],   // the host objects must exist
    // 'authInfo' => '...',  generated when left out
    // 'dsData'   => [['keyTag' => 12345, 'alg' => 13, 'digestType' => 2, 'digest' => '49FD46E6...']],
    // 'fee'      => ['amount' => '500.00', 'currency' => 'INR'],   // needed for premium prices
]);
$created->authInfo;     // store it: it is the transfer code
$created->pending;      // true when the registry answered 1001 (it finishes later)

// An internationalised name under .भारत, with the registry's IDN table: in Unicode ('उदाहरण.भारत', needs ext-intl) or as xn--
$client->domain->create(['name' => 'xn--p1b6ci4b4b3a.xn--h2brj9c', 'idnTable' => 'hi', 'registrant' => 'EXAMPLE_7K2Q9ZBD', 'contacts' => ['admin' => 'EXAMPLE_7K2Q9ZBD']]);

// Renew: curExpDate is the current expiry day, so a retried renew cannot charge twice
$info = $client->domain->info('example.in');
$client->domain->renew('example.in', $info->date->exDate, 1);   // a stale day is refused with EPP 2004

// Update: add, rem, chg (the registry applies removals, then changes, then additions)
$client->domain->update('example.in', [
    'add' => ['nameservers' => ['ns3.example.net'], 'statuses' => ['clientHold']],
    'rem' => ['nameservers' => ['ns1.example.net'], 'contacts' => [['type' => 'tech', 'id' => 'EXAMPLE_OLDTECH1']]],
    'chg' => ['registrant' => 'EXAMPLE_OWNER2'],
]);
$client->domain->update('example.in', ['rem' => ['dsData' => 'all']]);   // remove every DS record

// Delete, restore (redemption grace period) and the restore report
$client->domain->delete('example.in');
$client->domain->restore('example.in');
$client->domain->restoreReport('example.in', [
    'preData'    => 'Name servers ns1.example.net, ns2.example.net; registrant EXAMPLE_7K2Q9ZBD',
    'postData'   => 'The same',
    'delTime'    => '2026-12-01T10:00:00Z',
    'resTime'    => '2026-12-03T09:00:00Z',
    'resReason'  => 'Deleted by mistake',
    'statements' => [
        'This registrar has not restored the domain name in order to assume the rights to use or sell it for itself or for any third party.',
        'The information in this report is true to the best of this registrar\'s knowledge.',
    ],
]);

// Transfers in: a domain of another registrar, with the auth code its owner gave you
$client->domain->transferRequest('example-transfer.in', ['authInfo' => 'code-from-the-owner']);  // 'years', 'fee' optional
$client->domain->transferQuery('example-transfer.in');
$client->domain->transferCancel('example-transfer.in');   // as the gaining registrar
// Transfers out: another registrar asked for one of your domains
$client->domain->transferApprove('example-away1.in');     // as the losing registrar
$client->domain->transferReject('example-away2.in');      // as the losing registrar
```

### Domain helpers

```php
// Name servers to exactly this list; missing host objects are created first
$r = $client->domain->setNameservers('example.in', [
    'ns1.example.net',
    ['name' => 'ns1.example.in', 'addrs' => ['203.0.113.10']],   // a host inside .in needs glue: its real public IP
]);
$r->added; $r->removed; $r->hostsCreated; $r->changed();

$client->domain->setLock('example.in', true);          // clientTransferProhibited on (false: off); ->changed
$client->domain->getAuthCode('example.in');            // ->authInfo (null when you do not sponsor it), ->sponsored
$client->domain->resetAuthCode('example.in');          // a new secure random code; ->authInfo
$client->domain->setContacts('example.in', ['registrant' => 'EXAMPLE_OWNER2', 'tech' => 'EXAMPLE_TECH0001']);
// each role given becomes exactly that id (or list of ids); roles left out are not touched
```

### Retrying a create safely

When `create()` ends in a `timeout`, `transport` or `protocol` error, the registry may have made the
domain before the answer was lost. Retry it in a new session; if the retry says the name exists
(EPP 2302), read it with `info()`: when `sponsored` is true, the first create was yours and the domain is
registered; otherwise another registrar holds it.

```php
$input = ['name' => 'example-new.in', 'registrant' => 'EXAMPLE_7K2Q9ZBD', 'contacts' => ['admin' => 'EXAMPLE_7K2Q9ZBD']];
try {
    $created = $client->domain->create($input);
} catch (NixiEppException $e) {
    if (!in_array($e->kind, [NixiEppException::TIMEOUT, NixiEppException::TRANSPORT, NixiEppException::PROTOCOL], true)) {
        throw $e;
    }
    $client->connect();                         // a new session
    try {
        $created = $client->domain->create($input);
    } catch (NixiEppException $again) {
        if ($again->eppCode !== 2302 || !$client->domain->info($input['name'])->sponsored) {
            throw $again;
        }
        // 2302 and sponsored: the first create went through
    }
}
```

`host->ensure()` and `setNameservers()` already do the same for hosts: a 2302 on a host that is yours
counts as existing, and a host of another registrar is never taken over.

The same rule holds for every command that changes something: after a lost answer, read the object
before you send the change again. Renew needs no read: its `curExpDate` makes a second renew fail with
EPP 2004 instead of charging twice.

### Contacts

```php
$c = $client->contact->create([
    // 'id' => 'EXAMPLE_7K2Q9ZBD',   // generated from contactIdPrefix when left out
    'name'   => 'Asha Rao',
    'org'    => 'Example Pvt Ltd',
    'street' => ['12 MG Road', 'Floor 3'],   // 1 to 3 lines
    'city'   => 'Bengaluru',
    'sp'     => 'Karnataka',
    'pc'     => '560001',
    'cc'     => 'IN',                        // ISO 3166 two-letter code
    'voice'  => '+91.8012345678',            // +CC.NUMBER
    'email'  => 'asha@example.in',
]);
$c->id; $c->authInfo;   // the id in the registry's lower case, for example example_7k2q9zbd

$client->contact->check([$c->id])->available($c->id);   // false: it exists now
$client->contact->info($c->id);
$client->contact->update($c->id, ['chg' => ['email' => 'new@example.in', 'fax' => '']]);  // '' clears the fax
$client->contact->delete($c->id);                       // only while no domain uses it
```

Postal fields must be plain ASCII: the registry refuses other characters in the international address
(EPP 2005), so the library refuses them first and names the field.

The registry keeps contact ids in lower case: `create(['id' => 'EXAMPLE_7K2Q9ZBD', ...])` answers
`example_7k2q9zbd`, and `->id` is the registry's form. Store that one. Ids are compared without case
everywhere in the library (`setContacts()` sees `EXAMPLE_1` and `example_1` as the same contact).

### Hosts (name servers)

The addresses below (`203.0.113.x`, `2001:db8::x`) are documentation examples: put your name server's
real public addresses there. The registry refuses documentation, private, loopback, link-local,
multicast and other special-use addresses as glue (OT&E answers 2306 "forbidden by rule ... Reserved
for TEST-NET-1"), so the library refuses them first and names the field. A host inside `.in` or
`.भारत` (`ns1.example.in`) needs at least one address (OT&E: 2308 "requires glue"); a host elsewhere
(`ns1.example.net`) takes none. An address you remove may be anything. (The README's examples run in
the test suite against a test registry, with the test-only `allowDocumentationAddresses` option.)

```php
$client->host->check(['ns1.example.in']);
$client->host->create('ns1.example.in', ['203.0.113.10', '2001:db8::10']);   // glue for a host inside .in
$client->host->create('ns4.example.net');                                    // a host elsewhere takes no IPs
$client->host->info('ns1.example.in')->addrs;
$client->host->update('ns1.example.in', ['add' => ['addrs' => ['203.0.113.11']], 'rem' => ['addrs' => ['203.0.113.10']]]);
$client->host->setAddresses('ns1.example.in', ['203.0.113.11']);   // exactly this list
$client->host->ensure(['ns1.example.net', 'ns2.example.net']);     // ->created, ->existing (hosts elsewhere only)
$client->host->delete('ns1.example.in');
```

### Messages (poll)

```php
while (($m = $client->poll->request())->code === 1301) {
    echo $m->qDate, ' ', $m->text, PHP_EOL;          // for example "Transfer requested."
    if ($m->transfer !== null) {
        echo $m->transfer->name, ' ', $m->transfer->trStatus, PHP_EOL;
    }
    $client->poll->ack($m->id);
}
```

### Results

Every result carries `code`, `message`, `clTRID` and `svTRID` (quote the `svTRID` to registry support).
Dates are ISO 8601 strings in UTC (`2027-12-12T08:30:00.000Z`), and `$result->date` holds their UTC
days (`2027-12-12`). Results are small readonly objects, so your IDE completes their fields and
`json_encode()` turns them into JSON.

### Logging

The `logger` callable gets one array per event: `type` (`connect`, `command`, `warning`, `error`,
`close`), `command`, `clTRID`, `code`, `ms`, and the `request` and `response` XML with every password and
auth code replaced by `***`. A logger that throws never breaks the session.

### Utilities

```php
NixiEppClient::generateAuthCode();              // 16 characters from a secure random source
NixiEppClient::generateContactId('EXAMPLE');    // EXAMPLE_7K2Q9ZBD (16 characters at most)
```

## Errors

Everything throws one class, `AllsWeb\NixiEpp\NixiEppException`, with `kind`, `retryable`, `eppCode`,
`clTRID`, `svTRID`, `reasons` and a message that never holds a password, auth code or key.

```php
use AllsWeb\NixiEpp\NixiEppException;

try {
    $client->domain->create(['name' => 'example.in', 'registrant' => 'EXAMPLE_7K2Q9ZBD', 'contacts' => ['admin' => 'EXAMPLE_7K2Q9ZBD']]);
} catch (NixiEppException $e) {
    if ($e->kind === NixiEppException::COMMAND && $e->eppCode === 2302) {
        // the name is taken
    } elseif ($e->retryable) {
        // try again later (in a new session when the session is out of step)
    } else {
        throw $e;
    }
}
```

| kind | retryable | what happened | what to do |
|---|---|---|---|
| `config` | no | an option or a file is wrong (certificate, key, CA, password over 16 characters) | fix the configuration; the message names the field |
| `client_cert` | no | the registry refused your client certificate | install the current certificate from the console, for the right environment |
| `server_cert` | no | the registry's certificate did not verify | check `caFile` (or leave it out to use the bundled root) and the host |
| `connect` | yes | no TCP connection (refused, DNS, not whitelisted) | check the IP whitelist, port 700 and DNS |
| `timeout` | yes | no answer in time; the session is closed | connect again; check the whitelist if it never answers |
| `transport` | yes | the connection broke | connect again |
| `protocol` | yes | a bad frame, a wrong or missing `clTRID`, non-EPP data, or a session the registry already closed; the session is closed | connect again; nothing more was sent on the old session |
| `auth` | no | the login was refused (2200, 2201, 2501) | check `clientId`, password and certificate. Do not retry in a loop: repeated failures can lock the account |
| `command` | only 2400 and 2500–2502 | the registry refused the command (EPP 2000 or higher) | read `eppCode` and the message; 2500–2502 also ended the session |
| `validation` | no | a value was refused before anything was sent | fix the value; the message names the field |

## Troubleshooting

**`config: not connecting: the client certificate expired on ...`**
Make a new key and CSR, upload the CSR in the console, and use the new certificate. Watch
`checkCredentials()->warnings`: it warns 30 days ahead.

**`config: not connecting: privateKey does not belong to the certificate`**
The certificate was issued for another key. Use the key you made the CSR with, or make a new CSR.

**`config: ... lists the CA chain before your own certificate`**
Put your certificate first in the file, then the CA certificates (or use the leaf download alone).

**`config: ... holds a certificate signing request (CSR), not a certificate`**
You passed the CSR. Upload it in the console and use the certificate it gives back.

**`server_cert: ... did not verify`**
The library verifies the registry with the bundled TRS 2026 root (valid to 4 March 2031). If the
registry announces a new server CA, download the server CA chain from the console and pass it as
`caFile`. With a `host` override, `caFile` is required.

**`timeout` or `connect` on every connect (IP not whitelisted)**
The registry drops connections from addresses it does not know. Whitelist the server's public outbound
IP in the console for that environment, and allow outbound TCP port 700 in your firewall.

**`client_cert: ... refused this client certificate`**
The certificate is expired, revoked after a reissue, or belongs to the other environment. OT&E and
production certificates are not interchangeable.

**`auth: login failed: Authentication error [EPP 2200]`**
Wrong `clientId` or password, or the certificate was issued for another client ID (the registry checks
the certificate's common name against `clientId`; `checkCredentials()` warns about that). Stop and fix
it: repeated failed logins can lock the account.

**`command: ... Session limit exceeded [EPP 2502]`**
A registrar may hold at most 10 sessions at once, and sessions that were not closed count until they
time out. Close every client (`close()` or `withSession()`), share one client per worker, and retry
after a short wait.

**`config: password is longer than 16 characters`**
EPP allows 6 to 16 characters, and longer passwords need the Login Security extension (RFC 8807), which
the .IN Registry does not offer. Set a password of 6 to 16 characters in the console.

**`command: ... Command syntax error [EPP 2001]`**
The registry validates every command against the XML schema. This library's commands are tested against
those schemas; if you see 2001, please open an issue with the logged request (it is already masked).

**`validation: name must be plain ASCII` / EPP 2005 "string contains non-ASCII characters"**
Write the contact's international address in English letters, digits and punctuation.

**`validation: ... has non-ASCII characters: install the PHP intl extension`**
A domain or host name in Unicode needs `ext-intl` to be converted. Install it (`apt install php-intl`,
or `docker-php-ext-install intl`), or pass the name's `xn--` form.

**`command: domain:renew failed: Parameter value range error [EPP 2004]`**
`curExpDate` must be the current expiry day. A retried renew sends the old day and is refused with 2004
(OT&E's reason: "cannot renew example.in - incorrect expiry date: 2028-12-12 ... vs 2027-12-12"), which
is how the registry stops a double charge: read `info()` again and check `date->exDate` before retrying.

**`validation: addrs[0] 192.0.2.53 is a documentation address ...`** / EPP 2306 "forbidden by rule"
Glue must be the name server's public address. Use the address your name server answers on.

**`validation: ns1.example.in is inside a zone of the .IN Registry, so it needs at least one IP address`** / EPP 2308 "requires glue"
Create the host with its addresses: `host->create('ns1.example.in', ['<public IPv4>'])`, or in
`setNameservers()` pass `['name' => 'ns1.example.in', 'addrs' => [...]]`.

**`command: domain:create failed: ... (idn table hin_deva invalid for this tld) [EPP 2004]`** or **`(idn_table required for idn)`**
IDN is not available under `.in` with the tables known so far (the table `hi` is the registry's
`hin_deva`); `.भारत` with `hi` works. See
[Can I register internationalised (IDN) names?](#can-i-register-internationalised-idn-names).

**`command: domain:create failed: ... (invalid idn "à¤ªà¤°..." for table "hin_deva") [EPP 2004]`**
The label holds a character the table does not allow (on OT&E: Devanagari digits). The registry quotes
the name garbled (UTF-8 read as Latin-1); the library never relies on an echoed U-label, so results
still carry the name you sent and its `uname`.

**`command: contact:delete failed: ... (object ... is still in use) [EPP 2305]`**
A domain still names the contact. A deleted domain keeps its contacts while it is in `pendingDelete`
(the redemption period), so delete the contact after the registry has purged the domain.

**`protocol: ... not sent: the session ended (the registry closed the connection ...)`**
The registry ends a session after 30 seconds without a command. Nothing was sent. Call `connect()`
again, or send `hello()` every 20 seconds or so while a worker waits.

**`config: ... not sent: the client is busy with another command`**
Your logger (or a signal handler) sent a command on the client that was waiting for an answer. Use a
second client for that work.

## Security notes

- **Key storage:** keep the key outside any web root, owned by the user PHP runs as, with mode 600
  (`chmod 600 client.key`). Never commit it. Load the password from the environment or a secrets store.
- **PEM strings:** PHP's OpenSSL reads certificates and keys from files only. When you pass PEM strings,
  the library writes them to a private (0600) temporary file for the handshake and deletes it right
  after. Prefer file paths in production.
- **Verification:** the registry's certificate, host name and expiry are always checked, with TLS 1.2 or
  newer. There is no option to turn this off, so the password never goes to an unverified server.
- **Logs:** the logger and every error message mask `pw`, `newPW` and `authInfo` at any depth, and any
  secret the registry echoes back. The password, the key, its passphrase and auth codes in flight are
  kept in objects that show only `***`, so `print_r()`, `var_dump()` and `var_export()` of the client or
  of `$client->domain`, `$client->host`, `$client->contact` and `$client->poll` never show them, and
  exceptions carry no call arguments in their stack traces (on PHP 8.1 as well, where
  `#[\SensitiveParameter]` does not exist). `print_r()` and `var_dump()` of a result mask its auth code.
- **Trust:** only the bundled registry root (or your `caFile`) is trusted. The library sets an empty
  `capath`, so a CA folder from php.ini (`openssl.capath`) adds nothing.
- **Whitelisting:** the registry admits only whitelisted IPs; keep that list to the servers that need it.
- **Report a vulnerability** privately: see [SECURITY.md](SECURITY.md).

## Performance

One client holds one session: it logs in once and sends any number of commands, with no reconnect per
command. Measured with `php tests/bench.php` against the fake registry on the same machine (so the
numbers show the library's own cost, not the network's):

| | PHP 8.6 (macOS, OpenSSL 4.1) | PHP 8.1 (Docker, OpenSSL 3.5) |
|---|---|---|
| load the library and build a client, fresh process | 2.3 ms median, 2.4 ms p95 | 3.1 ms median, 3.6 ms p95 |
| 1,000 domain checks in one session | 0.16 ms median, 0.23 ms p95 per command | 0.08 ms median, 0.10 ms p95 per command |
| logins for those 1,000 commands | 1 | 1 |
| peak memory | 4 MB | 4 MB |

Against the real registry, each command costs one network round trip plus the registry's own time.

## OT&E live suite

The offline tests prove the library against a fake registry. The OT&E live suite runs the same
scenarios against the real registry's test system with **your own OT&E accounts**, and records what the
registry answers. It is opt-in and never runs in CI. It refuses the production host and any host
without an `ote` label, never holds more than four sessions at once, tries exactly one wrong password,
and deletes what it created at the end.

It needs PHP 8.1 or newer with `openssl` and `dom`, on a server whose IP is whitelisted for OT&E. It
needs no Composer and no `vendor/` folder. Run it from a **git clone** of this repository: the
Composer package and a plain `git archive` leave `tests/` out (it is export-ignored), so the suite is
not in them.

```bash
git clone https://github.com/allswebtech/nixi-epp-php.git
cd nixi-epp-php
```

Then set the variables and run it:

```bash
export NIXI_OTE_A_CLIENT_ID=example_in NIXI_OTE_A_PASSWORD='...' \
       NIXI_OTE_A_CERT=/etc/nixi-epp/ote-a.crt NIXI_OTE_A_KEY=/etc/nixi-epp/ote-a.key
export NIXI_OTE_B_CLIENT_ID=example2_in NIXI_OTE_B_PASSWORD='...' \
       NIXI_OTE_B_CERT=/etc/nixi-epp/ote-b.crt NIXI_OTE_B_KEY=/etc/nixi-epp/ote-b.key
php tests/ote/run.php
```

| Variable | Default | What it is |
|---|---|---|
| `NIXI_OTE_A_CLIENT_ID`, `_PASSWORD`, `_CERT`, `_KEY`, `_PASSPHRASE` | (required; passphrase optional) | account A: most scenarios run here |
| `NIXI_OTE_B_CLIENT_ID`, `_PASSWORD`, `_CERT`, `_KEY`, `_PASSPHRASE` | (required; passphrase optional) | account B, a second registrar for transfers |
| `NIXI_OTE_HOST`, `NIXI_OTE_PORT` | `epp.ote.nixiregistry.in`, `700` | another host needs `NIXI_OTE_CA` |
| `NIXI_OTE_CA` | the bundled OT&E root | the server CA file |
| `NIXI_OTE_PREFIX` | `OTE` | starts the clTRIDs and the contact ids |
| `NIXI_OTE_OUT` | `./ote-report-<time>` | folder for `report.json` and `transcript.log` |
| `NIXI_OTE_ONLY` | all | scenario ids to run, for example `S03,S07` |
| `NIXI_OTE_GLUE_IPV4`, `NIXI_OTE_GLUE_IPV6` | (none: S05 is skipped) | public addresses of a name server you control, for the glue host of S05; the registry refuses documentation addresses |
| `NIXI_OTE_ALLOW_PASSWORD_CHANGE` | off | `1` runs S15: change A's password and change it back |
| `NIXI_OTE_IDLE_SECONDS` | `45` | how long S14 waits for the registry to close an idle session |
| `NIXI_OTE_TRANSFER_WAIT` | `0` | seconds to wait for the registry to approve a transfer, when the losing registrar cannot |
| `NIXI_OTE_IDN_TABLE` | `hi` | the IDN table for the IDN create |
| `NIXI_OTE_READ_TIMEOUT` | `60` | seconds to wait for each answer |

The scenarios: S01 greeting and login of both accounts; S02 contacts; S03 domain check; S04 domain
create, info, and what account B sees with no, a wrong and the right auth code; S05 an in-zone host
with your glue addresses; S06 name servers, lock, contact and auth code
changes; S07 renew, a renew with the old `curExpDate` (must be refused) and a 2-year renew; S08 a
transfer from A to B with a wrong code, a reject, an approve and a cancel; S09 the message queues;
S10 deletes inside and after the add grace period and a restore; S11 fees; S12 DNSSEC; S13 an IDN name
under `.in` and under `.भारत` (each create is recorded, since OT&E refused the table under `.in`);
S14 three sessions at once and the idle timeout; S16 one wrong-password login on B; then the cleanup;
S15 (password change) runs last, only when allowed. Names look like `ote-<time>-<n>.in`.

Each line printed is `PASS`, `FAIL` or `NOTE` (recorded only). `report.json` lists every step with
`id`, `command`, `expected`, `code`, `msg`, `reason`, `kind`, `ms` and `pass`; `transcript.log` holds
every command and answer with passwords and auth codes masked. Contacts of a domain that the cleanup
left in `pendingDelete` cannot be deleted yet (2305): they are listed as leftovers, which is expected.
The exit code is 0 when every step
passed, 1 when one failed and 2 when the suite refused to start. If S15 stops halfway, it prints which
password is in force, and the temporary one is in `password-recovery.txt` (mode 600) in the report folder.

## FAQ

### How do I connect to the NIXI EPP server?
Use TLS on port 700 with the client certificate from the registry console: `epp.nixiregistry.in` for
production and `epp.ote.nixiregistry.in` for OT&E. With this library, pass `environment`, `clientId`,
`password`, `certificate` and `privateKey` and call `connect()`; your server's IP must be whitelisted.

### Which certificate file do I use?
The certificate (leaf) download, or the full chain, as `certificate`, with the key you made the CSR with
as `privateKey`. You do not need the server CA chain or the client CA: the library bundles the server
root.

### Does NIXI support loginSec?
No. The .IN Registry does not offer the Login Security extension (RFC 8807), so the EPP password must be
6 to 16 characters; the library refuses a longer one with a clear message.

### Is this the Tucows Registry EPP client?
It is an EPP client for the .IN Registry, whose EPP platform Tucows Registry Services (TRS) operates, so
it follows Tucows Registry's EPP rules for `.in`. It is unofficial and not made or endorsed by Tucows,
NIXI or the .IN Registry.

### What is the .IN Registry / inregistry EPP?
It is the EPP (Extensible Provisioning Protocol) interface of the .IN Registry, run by NIXI, through which
accredited registrars register and manage `.in` domains. This library is a PHP client for it.

### What is the difference between .in and .co.in?
Both are run by the .IN Registry. `example.in` is a second-level name; `example.co.in` is under one of the
registry's second-level zones (`co.in`, `net.in`, `org.in`, `firm.in`, `gen.in`, `ind.in` and others).
The commands are the same for both: the library accepts any name of two or three labels ending in `.in`
or `.भारत` (the registry's internationalised top-level domain, `xn--h2brj9c`) and leaves the zone rules
to the registry.

### Can I register internationalised (IDN) names?
Yes. Pass the name in Unicode when PHP's `intl` extension is installed (it is converted to its `xn--`
form with the UTS #46 rules), or pass the `xn--` form yourself. Give `idnTable` on create (for example
`hi`); the library then sends the idn-1.0 extension with the table and the Unicode name. Results carry
`uname`, the Unicode form, with or without `intl`.

What the registry answered on OT&E (12 Dec 2026), for a label of Devanagari letters:

| Zone | idn extension | Answer |
|---|---|---|
| `.भारत` (`xn--h2brj9c`) | table `hi` | 1000: created, and `info()` works |
| `.in` | table `hi` | 2004 "idn table hin_deva invalid for this tld" |
| `.in` | none | 2004 "idn_table required for idn" |

So IDN is not available on `.in` with the tables we know; it is on `.भारत` with `hi`. The library does
not refuse an IDN under `.in` itself, because the registry may offer another table; when the registry
refuses an internationalised name, the error message links to this answer. Under `.भारत`, a label
holding Devanagari digits (`परीक्षा०८३४०२`) was refused with 2004 "invalid idn ... for table hin_deva":
use letters. The registry echoes U-labels garbled (UTF-8 read as Latin-1), so this library never takes
a name from an echo: results keep the A-label you sent and compute `uname`.

### What is the difference between OT&E and production?
OT&E is the registry's test system: same commands, nothing real, its own password, certificate and IP
whitelist. Production is live: names you create there are registered and charged. Start on OT&E.

### Can I run several sessions at once?
Yes, one client per session, up to the registry's limit of 10 concurrent sessions per registrar. Clients
share no state, so many can live in one PHP process.

### How do I keep a session open in a long-running worker?
The registry ends a session after 30 seconds without a command. Call `hello()` every 20 seconds or so
while idle, or connect again when you have work.

### Does it work with WHMCS?
This is a library for your own code. For WHMCS, use the
[.IN Registry registrar module for WHMCS](https://github.com/allswebtech/inregistry-registrars-whmcs-module).

## Related

- [nixi-epp for Node.js](https://github.com/allswebtech/nixi-epp-node): the same API in TypeScript.
- [.IN Registry registrar module for WHMCS](https://github.com/allswebtech/inregistry-registrars-whmcs-module).
- RFC [5730](https://www.rfc-editor.org/rfc/rfc5730) (EPP), [5731](https://www.rfc-editor.org/rfc/rfc5731)
  (domains), [5732](https://www.rfc-editor.org/rfc/rfc5732) (hosts), [5733](https://www.rfc-editor.org/rfc/rfc5733)
  (contacts), [5734](https://www.rfc-editor.org/rfc/rfc5734) (TCP transport), [3915](https://www.rfc-editor.org/rfc/rfc3915)
  (grace periods), [5910](https://www.rfc-editor.org/rfc/rfc5910) (DNSSEC).

## Contributing

Contributions are welcome, from a typo fix to a new command. The tests run offline with no setup:
`php tests/run.php`. See [CONTRIBUTING.md](CONTRIBUTING.md), and please follow the
[Code of Conduct](CODE_OF_CONDUCT.md).

## License

[MIT](LICENSE) © AllsWeb ([www.allsweb.com](https://www.allsweb.com)).
