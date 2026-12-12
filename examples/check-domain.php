<?php

declare(strict_types=1);

// Is a name free, and what does it cost? php examples/check-domain.php example.in example.co.in

require __DIR__ . '/config.php';

use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\NixiEppException;

$names = array_slice($argv ?? [], 1) ?: ['example.in'];

try {
    $result = exampleClient()->withSession(function (NixiEppClient $c) use ($names) {
        $withFee = $c->greeting()?->offers(NixiEppClient::EXT_FEE) ?? false;
        return $c->domain->check($names, $withFee ? ['fee' => ['command' => 'create', 'years' => 1]] : []);
    });
    foreach ($result->domains as $d) {
        $price = $d->fee !== null ? " ({$d->fee->total} {$d->fee->currency} a year)" : '';
        echo str_pad($d->name, 30), $d->available ? "available$price" : 'taken' . ($d->reason !== null ? ": {$d->reason}" : ''), "\n";
    }
} catch (NixiEppException $e) {
    fwrite(STDERR, "{$e->kind}: {$e->getMessage()}\n");
    exit(1);
}
