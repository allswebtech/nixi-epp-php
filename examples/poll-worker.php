<?php

declare(strict_types=1);

// A long-running worker that reads the registry's message queue: php examples/poll-worker.php
// It keeps one session open, sends hello() while idle (the registry ends idle sessions after
// 30 seconds), and connects again after a retryable failure.

require __DIR__ . '/config.php';

use AllsWeb\NixiEpp\NixiEppException;

$client = exampleClient();
while (true) {
    try {
        if (!$client->isConnected()) {
            $client->connect();
        }
        $m = $client->poll->request();
        if ($m->code === 1301 && $m->id !== null) {
            echo "[{$m->qDate}] {$m->text}", $m->transfer !== null ? " ({$m->transfer->name}: {$m->transfer->trStatus})" : '', "\n";
            // Handle the message here (update your database), then remove it from the queue.
            $client->poll->ack($m->id);
            continue;
        }
        sleep(20);
        $client->hello();
    } catch (NixiEppException $e) {
        fwrite(STDERR, "{$e->kind}: {$e->getMessage()}\n");
        if (!$e->retryable) {
            exit(1);   // fix the configuration first; repeated failed logins can lock the account
        }
        $client->close();
        sleep(30);
    }
}
