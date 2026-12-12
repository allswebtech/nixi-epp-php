<?php

declare(strict_types=1);

// Connects once with the client options in the JSON file given, and prints what happened. Run by
// tests/cases/13_review.php with "-d openssl.capath=..." to prove that php.ini adds no trust. It
// loads only the library (no test bootstrap), so nothing but its one result line is printed.

spl_autoload_register(static function (string $class): void {
    $prefix = 'AllsWeb\\NixiEpp\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__, 2) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\NixiEppException;

$options = json_decode((string) file_get_contents((string) ($argv[1] ?? '')), true);
try {
    (new NixiEppClient(is_array($options) ? $options : []))->connect();
    echo "CONNECTED\n";
} catch (NixiEppException $e) {
    echo 'refused ' . $e->kind . "\n";
}
