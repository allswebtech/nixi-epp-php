<?php

declare(strict_types=1);

/*
 * Shared settings for the examples, from environment variables, so no secret is written in a file:
 *
 *   export NIXI_EPP_ENV=ote                          # or production
 *   export NIXI_EPP_CLIENT_ID=example_in
 *   export NIXI_EPP_PASSWORD='your-epp-password'
 *   export NIXI_EPP_CERT=/etc/nixi-epp/client.crt
 *   export NIXI_EPP_KEY=/etc/nixi-epp/client.key
 *   export NIXI_EPP_KEY_PASS='...'                   # only for an encrypted key
 *
 * Run an example from the repository root: php examples/check-domain.php example.in
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use AllsWeb\NixiEpp\NixiEppClient;

/** @return array<string, mixed> */
function exampleOptions(): array
{
    $options = [
        'environment' => getenv('NIXI_EPP_ENV') ?: 'ote',
        'clientId' => (string) getenv('NIXI_EPP_CLIENT_ID'),
        'password' => (string) getenv('NIXI_EPP_PASSWORD'),
        'certificate' => (string) getenv('NIXI_EPP_CERT'),
        'privateKey' => (string) getenv('NIXI_EPP_KEY'),
        'contactIdPrefix' => 'EXAMPLE',
    ];
    if (getenv('NIXI_EPP_KEY_PASS')) {
        $options['passphrase'] = (string) getenv('NIXI_EPP_KEY_PASS');
    }
    return $options;
}

function exampleClient(): NixiEppClient
{
    return new NixiEppClient(exampleOptions());
}
