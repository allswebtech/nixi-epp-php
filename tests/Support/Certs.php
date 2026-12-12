<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Tests\Support;

/**
 * Throwaway X.509 material, generated once per test run in a private temporary folder
 * (mode 0700) that is removed at the end: a server CA and a client CA for the fake registry,
 * the client certificate, a rogue one, and the usual mistakes (CSR instead of certificate,
 * chain in the wrong order, wrong key, expired certificate, encrypted key).
 */
final class Certs
{
    private static ?string $dir = null;
    /** @var array<string, string> */
    private static array $files = [];

    public const CLIENT_ID = 'example_in';
    public const PASSPHRASE = 'test-passphrase';

    public static function dir(): string
    {
        if (self::$dir === null) {
            $dir = sys_get_temp_dir() . '/nixi-epp-test-' . bin2hex(random_bytes(6));
            if (!mkdir($dir, 0700)) {
                throw new \RuntimeException("cannot create $dir");
            }
            self::$dir = $dir;
            register_shutdown_function(static function () use ($dir): void {
                Files::removeTree($dir);
            });
            self::generate();
        }
        return self::$dir;
    }

    /** Path of a generated PEM file. */
    public static function path(string $name): string
    {
        self::dir();
        if (!isset(self::$files[$name])) {
            throw new \InvalidArgumentException("no test file $name");
        }
        return self::$files[$name];
    }

    public static function pem(string $name): string
    {
        return (string) file_get_contents(self::path($name));
    }

    private static function config(): string
    {
        $cnf = self::$dir . '/openssl.cnf';
        if (!is_file($cnf)) {
            file_put_contents($cnf, implode("\n", [
                '[req]', 'distinguished_name = dn', '[dn]',
                '[v3_ca]', 'basicConstraints = critical,CA:TRUE', 'keyUsage = critical,keyCertSign,cRLSign', 'subjectKeyIdentifier = hash',
                '[v3_server]', 'basicConstraints = CA:FALSE', 'subjectAltName = IP:127.0.0.1,DNS:localhost', 'extendedKeyUsage = serverAuth',
                '[v3_wrong_name]', 'basicConstraints = CA:FALSE', 'subjectAltName = DNS:wrong.invalid', 'extendedKeyUsage = serverAuth',
                '[v3_client]', 'basicConstraints = CA:FALSE', 'extendedKeyUsage = clientAuth', '',
            ]));
        }
        return $cnf;
    }

    /** @return array<string, mixed> */
    private static function opts(int $bits = 2048, ?string $section = null): array
    {
        $o = ['config' => self::config(), 'digest_alg' => 'sha256', 'private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        if ($section !== null) {
            $o['x509_extensions'] = $section;
        }
        return $o;
    }

    private static function key(int $bits = 2048): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(self::opts($bits));
        if ($key === false) {
            throw new \RuntimeException('openssl_pkey_new failed');
        }
        return $key;
    }

    private static function put(string $name, string $pem): void
    {
        $path = self::$dir . '/' . $name . '.pem';
        file_put_contents($path, $pem);
        chmod($path, 0600);
        self::$files[$name] = $path;
    }

    /**
     * @return array{0: \OpenSSLCertificate, 1: string}
     */
    private static function sign(string $cn, \OpenSSLAsymmetricKey $key, ?\OpenSSLCertificate $ca, \OpenSSLAsymmetricKey $caKey, int $days, string $section, int $serial): array
    {
        $csr = openssl_csr_new(['commonName' => $cn], $key, self::opts());
        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            throw new \RuntimeException('openssl_csr_new failed');
        }
        $cert = openssl_csr_sign($csr, $ca, $caKey, $days, self::opts(2048, $section), $serial);
        if ($cert === false || !openssl_x509_export($cert, $pem)) {
            throw new \RuntimeException("signing $cn failed");
        }
        return [$cert, $pem];
    }

    private static function keyPem(\OpenSSLAsymmetricKey $key, ?string $pass = null): string
    {
        openssl_pkey_export($key, $pem, $pass, self::opts());
        return $pem;
    }

    private static function generate(): void
    {
        $serial = 1;
        // Server side (what verifies the registry).
        $serverCaKey = self::key();
        [$serverCa, $serverCaPem] = self::sign('Test Registry Server Root CA', $serverCaKey, null, $serverCaKey, 3650, 'v3_ca', $serial++);
        self::put('serverCa', $serverCaPem);

        $serverKey = self::key();
        self::put('serverKey', self::keyPem($serverKey));
        [, $serverPem] = self::sign('127.0.0.1', $serverKey, $serverCa, $serverCaKey, 365, 'v3_server', $serial++);
        self::put('server', $serverPem);
        [, $wrongPem] = self::sign('wrong.invalid', $serverKey, $serverCa, $serverCaKey, 365, 'v3_wrong_name', $serial++);
        self::put('serverWrongName', $wrongPem);
        [, $selfPem] = self::sign('127.0.0.1', $serverKey, null, $serverKey, 365, 'v3_server', $serial++);
        self::put('serverSelfSigned', $selfPem);

        // Client side (what the registry console would issue).
        $clientCaKey = self::key();
        [$clientCa, $clientCaPem] = self::sign('Test Registry Client Root CA', $clientCaKey, null, $clientCaKey, 3650, 'v3_ca', $serial++);
        self::put('clientCa', $clientCaPem);

        $clientKey = self::key(4096);
        self::put('clientKey', self::keyPem($clientKey));
        self::put('clientKeyEncrypted', self::keyPem($clientKey, self::PASSPHRASE));
        [, $clientPem] = self::sign(self::CLIENT_ID, $clientKey, $clientCa, $clientCaKey, 365, 'v3_client', $serial++);
        self::put('client', $clientPem);
        self::put('clientChain', $clientPem . $clientCaPem);
        self::put('clientChainWrongOrder', $clientCaPem . $clientPem);
        self::put('clientCombined', $clientPem . self::keyPem($clientKey));

        $csr = openssl_csr_new(['commonName' => self::CLIENT_ID], $clientKey, self::opts());
        if (!$csr instanceof \OpenSSLCertificateSigningRequest || !openssl_csr_export($csr, $csrPem)) {
            throw new \RuntimeException('CSR export failed');
        }
        self::put('clientCsr', $csrPem);

        [, $expiredPem] = self::sign(self::CLIENT_ID, $clientKey, $clientCa, $clientCaKey, 0, 'v3_client', $serial++);
        self::put('clientExpired', $expiredPem);
        [, $shortPem] = self::sign(self::CLIENT_ID, $clientKey, $clientCa, $clientCaKey, 10, 'v3_client', $serial++);
        self::put('clientShort', $shortPem);
        [, $otherCnPem] = self::sign('other_in', $clientKey, $clientCa, $clientCaKey, 365, 'v3_client', $serial++);
        self::put('clientOtherCn', $otherCnPem);

        $smallKey = self::key(2048);
        self::put('smallKey', self::keyPem($smallKey));
        [, $smallPem] = self::sign(self::CLIENT_ID, $smallKey, $clientCa, $clientCaKey, 365, 'v3_client', $serial++);
        self::put('smallClient', $smallPem);

        $otherKey = self::key();
        self::put('otherKey', self::keyPem($otherKey));

        // A CA the registry does not trust, and a client certificate it signed.
        $rogueCaKey = self::key();
        [$rogueCa] = self::sign('Rogue CA', $rogueCaKey, null, $rogueCaKey, 3650, 'v3_ca', $serial++);
        [, $roguePem] = self::sign(self::CLIENT_ID, $clientKey, $rogueCa, $rogueCaKey, 365, 'v3_client', $serial++);
        self::put('rogueClient', $roguePem);

        // An expired CA: stands in for the two CAs of the console's server chain download that expired on 9 Nov 2026.
        $oldCaKey = self::key();
        [, $oldCaPem] = self::sign('Old Registry CA', $oldCaKey, null, $oldCaKey, 0, 'v3_ca', $serial++);
        self::put('expiredCa', $oldCaPem);
        self::put('serverCaBundle', $oldCaPem . $serverCaPem);
        while (openssl_error_string() !== false) {
            // OpenSSL's random-file notices are harmless here.
        }
    }
}
