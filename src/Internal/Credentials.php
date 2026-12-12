<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Internal;

use AllsWeb\NixiEpp\CredentialReport;

/**
 * The client certificate, its key and the CA, checked offline before any connection.
 *
 * OpenSSL's handshake errors say little, and the registry answers an expired or mismatched
 * certificate with a bare TLS alert, so every fault an admin can fix is found here first and
 * named in plain words. Nothing here ever returns or prints key material.
 *
 * @internal
 */
final class Credentials
{
    /** A certificate this close to its end gets a warning (days). */
    public const WARN_DAYS = 30;
    /** The registry console signs CSRs for RSA keys of at least this size (Dec 2026). */
    public const RSA_BITS = 4096;
    /** Largest PEM file read (bytes): a certificate chain is a few KB. */
    private const MAX_FILE = 1048576;

    private function __construct(
        public readonly CredentialReport $report,
        public readonly ?string $certPath,
        public readonly ?string $certPem,
        public readonly ?string $keyPath,
        public readonly ?string $keyPem,
        public readonly ?string $caPath,
        public readonly ?string $caPem,
    ) {
    }

    /**
     * A PEM text from a PEM string, a base64-encoded PEM (one line, as environment variables hold
     * it), or the path of a readable file. The value itself is never quoted in a message, since a
     * value that is none of these may be key material: only its label and length.
     *
     * @return array{text: ?string, path: ?string, error: ?string}
     */
    private static function load(string $value, string $label): array
    {
        if (str_contains($value, '-----BEGIN ')) {
            return ['text' => $value, 'path' => null, 'error' => null];
        }
        $v = trim($value);
        if (strlen($v) >= 64 && preg_match('/^[A-Za-z0-9+\/=\s]+$/', $v)) {
            $decoded = base64_decode(preg_replace('/\s+/', '', $v) ?? '', true);
            if (is_string($decoded) && str_contains($decoded, '-----BEGIN ')) {
                return ['text' => $decoded, 'path' => null, 'error' => null];
            }
        }
        // Base64 without a PEM header (a key or certificate body, its lines joined with spaces or
        // not) is key material, never a path: say so, and never echo it.
        $compact = preg_replace('/\s+/', '', $v) ?? '';
        if (strlen($compact) >= 64 && preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $compact)) {
            return ['text' => null, 'path' => null, 'error' => "$label looks like key or certificate material without its PEM header: pass the whole PEM text, with its -----BEGIN and -----END lines, or the path of the file (a value of " . strlen($v) . ' characters)'];
        }
        $unknown = ['text' => null, 'path' => null, 'error' => "$label is not a PEM string, a base64-encoded PEM or the path of a readable file (a value of " . strlen($v) . ' characters)'];
        // A path is one line, not too long, and names a file that exists.
        if ($v === '' || strlen($v) > 4096 || preg_match('/[\x00-\x1F]/', $v) || !@is_file($v) || !is_readable($v)) {
            return $unknown;
        }
        $size = @filesize($v);
        if ($size === false || $size > self::MAX_FILE) {
            return ['text' => null, 'path' => null, 'error' => "the $label file is too large to be a PEM file"];
        }
        $text = @file_get_contents($v);
        if ($text === false) {
            return ['text' => null, 'path' => null, 'error' => "the $label file cannot be read"];
        }
        return ['text' => $text, 'path' => $v, 'error' => null];
    }

    /** @return list<array{type: string, pem: string}> */
    private static function blocks(string $text): array
    {
        preg_match_all('/-----BEGIN ([A-Z0-9 ]+)-----.+?-----END \1-----/s', $text, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $b) {
            $out[] = ['type' => $b[1], 'pem' => $b[0]];
        }
        return $out;
    }

    /** @return list<array{x509: \OpenSSLCertificate, info: array<mixed>}> */
    private static function certificates(string $text): array
    {
        $out = [];
        foreach (self::blocks($text) as $b) {
            if ($b['type'] !== 'CERTIFICATE') {
                continue;
            }
            $x509 = @openssl_x509_read($b['pem']);
            $info = $x509 !== false ? openssl_x509_parse($x509) : false;
            if ($x509 !== false && is_array($info)) {
                $out[] = ['x509' => $x509, 'info' => $info];
            }
        }
        return $out;
    }

    /** A name value of openssl_x509_parse(): a string, or a list when the field repeats. */
    private static function value(mixed $v): ?string
    {
        if (is_string($v) || is_int($v)) {
            return (string) $v;
        }
        if (!is_array($v)) {
            return null;
        }
        $parts = [];
        foreach ($v as $item) {
            if (is_string($item) || is_int($item)) {
                $parts[] = (string) $item;
            }
        }
        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * The common name of the subject or issuer, else the whole name.
     *
     * @param array<mixed> $info
     */
    private static function name(array $info, string $part): ?string
    {
        $n = $info[$part] ?? null;
        if (!is_array($n)) {
            return null;
        }
        $cn = self::value($n['CN'] ?? null);
        if ($cn !== null && $cn !== '') {
            return $cn;
        }
        $parts = [];
        foreach ($n as $k => $v) {
            $parts[] = $k . '=' . (string) self::value($v);
        }
        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * The subject common name only.
     *
     * @param array<mixed> $info
     */
    private static function commonName(array $info): ?string
    {
        $n = $info['subject'] ?? null;
        return is_array($n) && is_string($n['CN'] ?? null) ? $n['CN'] : null;
    }

    /** @param array<mixed> $info */
    private static function time(array $info, string $key): int
    {
        $v = $info[$key] ?? 0;
        return is_int($v) ? $v : (int) (is_scalar($v) ? $v : 0);
    }

    private static function drainOpenSslErrors(): void
    {
        while (openssl_error_string() !== false) {
            // A later call must not report an error of this one.
        }
    }

    /** The bundled server CA of an environment. */
    public static function bundledCa(string $environment): string
    {
        return dirname(__DIR__, 2) . '/resources/ca/' . ($environment === 'ote' ? 'ote' : 'production') . '.pem';
    }

    public static function inspect(Options $o, int $now): self
    {
        $problems = [];
        $warnings = [];
        $subject = $issuer = $notBefore = $notAfter = $keyType = null;
        $daysLeft = $keyBits = null;
        $chain = 0;

        $cert = self::load($o->certificate, 'certificate');
        $key = self::load($o->privateKey->reveal(), 'privateKey');
        $certs = [];
        if ($cert['error'] !== null) {
            $problems[] = $cert['error'];
        } elseif ($cert['text'] !== null) {
            $certs = self::certificates($cert['text']);
            if ($certs === []) {
                $types = array_column(self::blocks($cert['text']), 'type');
                if (array_intersect($types, ['CERTIFICATE REQUEST', 'NEW CERTIFICATE REQUEST']) !== []) {
                    $problems[] = 'certificate holds a certificate signing request (CSR), not a certificate: upload the CSR in the registry console and use the certificate it gives back';
                } elseif (array_filter($types, static fn (string $t): bool => str_contains($t, 'PRIVATE KEY')) !== []) {
                    $problems[] = 'certificate holds a private key, not a certificate: pass the key as privateKey and the signed certificate as certificate';
                } else {
                    $problems[] = 'certificate holds no PEM certificate (-----BEGIN CERTIFICATE-----); convert a DER file with: openssl x509 -inform der -in cert.cer -out cert.pem';
                }
            }
        }

        $pkey = null;
        if ($key['error'] !== null) {
            $problems[] = $key['error'];
        } elseif ($key['text'] !== null) {
            $keyBlocks = array_values(array_filter(self::blocks($key['text']), static fn (array $b): bool => str_ends_with($b['type'], 'PRIVATE KEY')));
            if ($keyBlocks === []) {
                $problems[] = 'privateKey holds no PEM private key (-----BEGIN PRIVATE KEY-----)';
            } else {
                $encrypted = str_contains($keyBlocks[0]['type'], 'ENCRYPTED') || str_contains($keyBlocks[0]['pem'], 'Proc-Type: 4,ENCRYPTED');
                if ($encrypted && $o->passphrase === null) {
                    $problems[] = 'privateKey is encrypted: pass its passphrase';
                } else {
                    $pkey = @openssl_pkey_get_private($keyBlocks[0]['pem'], $o->passphrase?->reveal() ?? '');
                    if ($pkey === false) {
                        $pkey = null;
                        $problems[] = $encrypted ? 'the passphrase does not open privateKey' : 'privateKey could not be read as a private key';
                    }
                }
            }
        }

        if ($certs !== []) {
            $leaf = $certs[0];
            $chain = count($certs) - 1;
            if ($pkey !== null && !openssl_x509_check_private_key($leaf['x509'], $pkey)) {
                $match = null;
                foreach (array_slice($certs, 1) as $c) {
                    if (openssl_x509_check_private_key($c['x509'], $pkey)) {
                        $match = $c;
                        break;
                    }
                }
                if ($match !== null) {
                    $problems[] = 'certificate lists the CA chain before your own certificate: put your certificate (' . self::name($match['info'], 'subject') . ') first, then the chain';
                    $leaf = $match;
                } else {
                    $problems[] = 'privateKey does not belong to the certificate (' . self::name($leaf['info'], 'subject') . '): use the certificate the registry issued for the CSR made with this key';
                }
            }
            $info = $leaf['info'];
            $subject = self::name($info, 'subject');
            $issuer = self::name($info, 'issuer');
            $from = self::time($info, 'validFrom_time_t');
            $to = self::time($info, 'validTo_time_t');
            $notBefore = gmdate('Y-m-d\TH:i:s\Z', $from);
            $notAfter = gmdate('Y-m-d\TH:i:s\Z', $to);
            $daysLeft = intdiv($to - $now, 86400);
            if ($to <= $now) {
                $problems[] = 'the client certificate expired on ' . gmdate('Y-m-d H:i', $to) . ' UTC: make a new CSR, upload it in the registry console and use the new certificate';
            } elseif ($from > $now) {
                $problems[] = 'the client certificate is not valid before ' . gmdate('Y-m-d H:i', $from) . ' UTC: check this computer\'s clock, or wait';
            } elseif ($to - $now <= self::WARN_DAYS * 86400) {
                $warnings[] = 'the client certificate expires on ' . gmdate('Y-m-d', $to) . " ($daysLeft days left): get a new one from the registry console now";
            }
            $cn = self::commonName($info);
            if ($o->clientId !== '' && $cn !== null && strcasecmp($cn, $o->clientId) !== 0) {
                $warnings[] = 'the certificate\'s common name "' . Validate::clip($cn) . '" is not the clientId "' . $o->clientId . '": the registry refuses a login whose clientId does not match the certificate (EPP 2200)';
            }
            foreach (array_slice($certs, 1) as $c) {
                $end = self::time($c['info'], 'validTo_time_t');
                if ($end - $now <= self::WARN_DAYS * 86400) {
                    $warnings[] = 'the certificate file also holds "' . self::name($c['info'], 'subject') . '", which ' . ($end <= $now ? 'expired' : 'expires') . ' on ' . gmdate('Y-m-d', $end) . ' (harmless while the registry trusts the rest of the chain)';
                }
            }
        }

        if ($pkey !== null) {
            $details = openssl_pkey_get_details($pkey);
            $keyBits = is_array($details) && is_int($details['bits'] ?? null) ? $details['bits'] : 0;
            $keyType = match (is_array($details) ? ($details['type'] ?? null) : null) {
                OPENSSL_KEYTYPE_RSA => 'RSA',
                OPENSSL_KEYTYPE_EC => 'EC',
                OPENSSL_KEYTYPE_DSA => 'DSA',
                default => 'other',
            };
            if ($keyType !== 'RSA' || $keyBits < self::RSA_BITS) {
                $warnings[] = "the key is $keyType $keyBits bits; the registry console signs certificates for RSA keys of at least " . self::RSA_BITS . ' bits, so make your next key that size';
            }
        }

        // The CA that verifies the registry: caFile when given, else the one bundled for the environment.
        $caPath = null;
        $caPem = null;
        if ($o->caFile === null && $o->hostOverridden) {
            $problems[] = 'host is overridden, so the bundled registry CA is not used: pass caFile with the CA that signed that server\'s certificate (verification is never turned off)';
        } else {
            $ca = $o->caFile !== null ? self::load($o->caFile, 'caFile') : ['text' => (string) @file_get_contents(self::bundledCa($o->environment)), 'path' => self::bundledCa($o->environment), 'error' => null];
            if ($ca['error'] !== null) {
                $problems[] = $ca['error'];
            } else {
                $caCerts = self::certificates((string) $ca['text']);
                $label = $o->caFile !== null ? 'caFile' : 'the bundled registry CA';
                $valid = array_filter($caCerts, static fn (array $c): bool => self::time($c['info'], 'validFrom_time_t') <= $now && self::time($c['info'], 'validTo_time_t') > $now);
                if ($caCerts === []) {
                    $problems[] = "$label holds no PEM certificate";
                } elseif ($valid === []) {
                    $problems[] = "every certificate in $label has expired: download the current server CA from the registry console and pass it as caFile";
                } else {
                    $last = max(array_map(static fn (array $c): int => self::time($c['info'], 'validTo_time_t'), $valid));
                    if ($last - $now <= self::WARN_DAYS * 86400) {
                        $warnings[] = "$label expires on " . gmdate('Y-m-d', $last) . ': get the new server CA from the registry console before then';
                    }
                    $caPath = $ca['path'];
                    $caPem = $ca['path'] === null ? $ca['text'] : null;
                }
            }
        }
        self::drainOpenSslErrors();

        $report = new CredentialReport(
            $subject,
            $issuer,
            $notBefore,
            $notAfter,
            $daysLeft,
            $keyType,
            $keyBits,
            $chain,
            $warnings,
            $problems,
        );
        return new self($report, $cert['path'], $cert['path'] === null ? $cert['text'] : null, $key['path'], $key['path'] === null ? $key['text'] : null, $caPath, $caPem);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['report' => $this->report];
    }
}
