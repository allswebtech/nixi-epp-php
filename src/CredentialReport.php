<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp;

/**
 * What NixiEppClient::checkCredentials() found in the certificate, key and CA, offline.
 *
 * `problems` stop connect() before it opens a connection; `warnings` do not. The report names
 * dates, sizes and certificate subjects only, never key material.
 */
final class CredentialReport
{
    /**
     * @param ?string $subject common name of your certificate (the registry matches it with clientId)
     * @param ?string $issuer common name of the CA that signed it
     * @param ?string $notBefore ISO 8601 UTC
     * @param ?string $notAfter ISO 8601 UTC
     * @param ?int $daysLeft whole days until notAfter (negative once expired)
     * @param ?string $keyType RSA, EC, DSA or other
     * @param int $chainCertificates CA certificates in the certificate file after your own
     * @param list<string> $warnings things that work today but need attention
     * @param list<string> $problems things that make connecting fail; empty when all is well
     */
    public function __construct(
        public readonly ?string $subject,
        public readonly ?string $issuer,
        public readonly ?string $notBefore,
        public readonly ?string $notAfter,
        public readonly ?int $daysLeft,
        public readonly ?string $keyType,
        public readonly ?int $keyBits,
        public readonly int $chainCertificates,
        public readonly array $warnings,
        public readonly array $problems,
    ) {
    }

    /** True when nothing stops a connection. */
    public function ok(): bool
    {
        return $this->problems === [];
    }
}
