<?php

declare(strict_types=1);

// Renews a domain for N years: php examples/renew-domain.php example.in 1

require __DIR__ . '/config.php';

use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\NixiEppException;

$name = $argv[1] ?? 'example.in';
$years = (int) ($argv[2] ?? 1);

try {
    $renewed = exampleClient()->withSession(function (NixiEppClient $c) use ($name, $years) {
        // curExpDate is the current expiry day the registry holds: read it right before renewing,
        // so a retry after a lost answer is refused (EPP 2004) instead of charged twice.
        $info = $c->domain->info($name, ['hosts' => 'none']);
        return $c->domain->renew($name, (string) $info->date->exDate, $years);
    });
    echo "$name now expires on {$renewed->date->exDate}\n";
} catch (NixiEppException $e) {
    fwrite(STDERR, "{$e->kind}: {$e->getMessage()}\n");
    exit(1);
}
