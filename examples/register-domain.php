<?php

declare(strict_types=1);

// Creates a contact and registers a domain with it: php examples/register-domain.php example.in
// Try it on OT&E first (NIXI_EPP_ENV=ote): on production the registration is real and charged.

require __DIR__ . '/config.php';

use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\NixiEppException;

$name = $argv[1] ?? 'example.in';

try {
    exampleClient()->withSession(function (NixiEppClient $c) use ($name) {
        if ($c->domain->check([$name])->available($name) !== true) {
            echo "$name is not available\n";
            return;
        }
        $contact = $c->contact->create([
            'name' => 'Asha Rao',
            'org' => 'Example Pvt Ltd',
            'street' => ['12 MG Road'],
            'city' => 'Bengaluru',
            'sp' => 'Karnataka',
            'pc' => '560001',
            'cc' => 'IN',
            'voice' => '+91.8012345678',
            'email' => 'asha@example.in',
        ]);
        echo "Contact {$contact->id} created\n";

        // Name servers must exist as host objects first.
        $c->host->ensure(['ns1.example.net', 'ns2.example.net']);

        $input = [
            'name' => $name,
            'years' => 1,
            'registrant' => $contact->id,
            'contacts' => ['admin' => $contact->id, 'tech' => $contact->id, 'billing' => $contact->id],
            'nameservers' => ['ns1.example.net', 'ns2.example.net'],
        ];
        try {
            $domain = $c->domain->create($input);
            echo "{$domain->name} registered until {$domain->date->exDate}", $domain->pending ? ' (pending at the registry)' : '', "\n";
            echo "Store its auth code safely: it is the transfer code.\n";
        } catch (NixiEppException $e) {
            // A lost answer (timeout, broken connection, out of step): the registry may have made the
            // domain. Retry in a new session; a 2302 on a domain we sponsor means the first create worked.
            if (!in_array($e->kind, [NixiEppException::TIMEOUT, NixiEppException::TRANSPORT, NixiEppException::PROTOCOL], true)) {
                throw $e;
            }
            $c->connect();
            try {
                $c->domain->create($input);
            } catch (NixiEppException $again) {
                if ($again->eppCode !== 2302 || !$c->domain->info($name)->sponsored) {
                    throw $again;
                }
            }
            echo "$name registered (the first answer was lost); read its auth code with getAuthCode()\n";
        }
        $c->domain->setLock($name, true);
    });
} catch (NixiEppException $e) {
    fwrite(STDERR, "{$e->kind}: {$e->getMessage()}\n");
    exit(1);
}
