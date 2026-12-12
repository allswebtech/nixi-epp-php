<?php

declare(strict_types=1);

use AllsWeb\NixiEpp\Tests\Support\Registry;

test('concurrency: two clients in one process keep separate sessions, clTRIDs and state', function () {
    $regA = new Registry();
    $regB = new Registry(['ext' => ['urn:ietf:params:xml:ns:secDNS-1.1']]);
    $a = $regA->client(['clTRIDPrefix' => 'AAA']);
    $b = $regB->client(['clTRIDPrefix' => 'BBB']);
    $a->connect();
    $b->connect();
    for ($i = 0; $i < 5; $i++) {
        eq(true, $a->domain->check(["a-$i-example.in"])->available("a-$i-example.in"));
        eq(true, $b->domain->check(["b-$i-example.in"])->available("b-$i-example.in"));
    }
    // A's session offers fees, B's does not: the extension lists are not shared.
    ok($a->domain->check(['fee-a-example.in'], ['fee' => ['command' => 'create']])->item('fee-a-example.in')?->fee !== null);
    throwsKind(fn () => $b->domain->check(['fee-b-example.in'], ['fee' => ['command' => 'create']]), AllsWeb\NixiEpp\NixiEppException::VALIDATION);
    // One session failing leaves the other in step.
    $regA->steer([['on' => 'domain:check', 'do' => 'wrong_cltrid']]);
    throwsKind(fn () => $a->domain->check(['x-example.in']), AllsWeb\NixiEpp\NixiEppException::PROTOCOL);
    ok($b->isConnected());
    eq(true, $b->domain->check(['still-fine-example.in'])->available('still-fine-example.in'));
    $a->close();
    $b->close();
    foreach ([[$regA, 'AAA-'], [$regB, 'BBB-']] as [$reg, $prefix]) {
        foreach ($reg->log() as $entry) {
            if (preg_match('#<clTRID>([^<]+)</clTRID>#', $entry['xml'], $m)) {
                ok(str_starts_with($m[1], $prefix), "$m[1] went to the right registry");
            }
        }
    }
    eq('logout', array_column($regB->log(), 'command')[count($regB->log()) - 1]);
    notContains('logout', implode(',', array_column($regA->log(), 'command')));
});
