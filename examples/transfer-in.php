<?php

declare(strict_types=1);

// Asks for a domain to be transferred to you: php examples/transfer-in.php example.in 'auth-code'

require __DIR__ . '/config.php';

use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\NixiEppException;

[$name, $authInfo] = [$argv[1] ?? 'example.in', $argv[2] ?? ''];

try {
    $t = exampleClient()->withSession(fn (NixiEppClient $c) => $c->domain->transferRequest($name, ['authInfo' => $authInfo]));
    echo "{$t->name}: {$t->trStatus}; the losing registrar ({$t->acID}) must act by {$t->date->acDate}\n";
} catch (NixiEppException $e) {
    // The message never contains the auth code, even when the registry quotes it.
    fwrite(STDERR, "{$e->kind}: {$e->getMessage()}\n");
    exit(1);
}
