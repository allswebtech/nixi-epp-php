<?php

declare(strict_types=1);

/*
 * Test bootstrap: no Composer needed (the suite runs on a bare php:8.1-cli image).
 * Every PHP notice, warning or deprecation fails the test that caused it.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');
ini_set('zend.assertions', '1');

spl_autoload_register(static function (string $class): void {
    $map = [
        'AllsWeb\\NixiEpp\\Tests\\Support\\' => __DIR__ . '/Support/',
        'AllsWeb\\NixiEpp\\' => dirname(__DIR__) . '/src/',
    ];
    foreach ($map as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});

set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    if ((error_reporting() & $no) === 0) {
        return false; // silenced with @
    }
    throw new ErrorException($msg, 0, $no, $file, $line);
});

require __DIR__ . '/Support/assert.php';
