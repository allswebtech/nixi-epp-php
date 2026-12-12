<?php

declare(strict_types=1);

// Checks the certificate and key offline, without connecting: php examples/check-credentials.php

require __DIR__ . '/config.php';

use AllsWeb\NixiEpp\NixiEppClient;

$report = NixiEppClient::checkCredentials(exampleOptions());

echo 'Certificate: ', $report->subject ?? '?', ' (issued by ', $report->issuer ?? '?', ")\n";
echo 'Valid until: ', $report->notAfter ?? '?', ' (', $report->daysLeft ?? '?', " days left)\n";
echo 'Key:         ', $report->keyType ?? '?', ' ', $report->keyBits ?? '?', " bits\n";
foreach ($report->warnings as $w) {
    echo "Warning: $w\n";
}
foreach ($report->problems as $p) {
    echo "Problem: $p\n";
}
echo $report->ok() ? "OK: nothing stops a connection.\n" : "Fix the problems above before connecting.\n";
exit($report->ok() ? 0 : 1);
