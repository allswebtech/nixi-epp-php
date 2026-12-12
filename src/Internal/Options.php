<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Internal;

use AllsWeb\NixiEpp\NixiEppException;

/**
 * The client's options, checked once. Holds the password and key: never printed.
 *
 * @internal
 */
final class Options
{
    public const HOSTS = [
        'production' => 'epp.nixiregistry.in',
        'ote' => 'epp.ote.nixiregistry.in',
    ];

    private const KNOWN = [
        'environment', 'clientId', 'password', 'certificate', 'privateKey', 'passphrase', 'caFile',
        'host', 'port', 'timeouts', 'logger', 'clTRIDPrefix', 'contactIdPrefix', 'allowDocumentationAddresses',
    ];

    /**
     * @param ?\Closure $logger called with one array per event
     */
    private function __construct(
        public readonly string $environment,
        public readonly string $clientId,
        public readonly Secret $password,
        public readonly string $certificate,
        public readonly Secret $privateKey,
        public readonly ?Secret $passphrase,
        public readonly ?string $caFile,
        public readonly string $host,
        public readonly int $port,
        public readonly bool $hostOverridden,
        public readonly float $connectTimeout,
        public readonly float $readTimeout,
        public readonly ?\Closure $logger,
        public readonly string $clTRIDPrefix,
        public readonly string $contactIdPrefix,
        /** Test-only: documentation addresses (RFC 5737, 3849) as glue, for a test registry. */
        public readonly bool $allowDocumentationAddresses = false,
    ) {
    }

    /**
     * @param array<mixed> $o
     * @param bool $credentialsOnly for checkCredentials(): clientId and password are optional
     * @throws NixiEppException config
     */
    public static function from(#[\SensitiveParameter] array $o, bool $credentialsOnly = false): self
    {
        foreach (array_keys($o) as $key) {
            if (!in_array($key, self::KNOWN, true)) {
                throw NixiEppException::config('unknown option "' . Validate::clip((string) $key) . '" (known: ' . implode(', ', self::KNOWN) . ')');
            }
        }
        $env = $o['environment'] ?? null;
        if (!is_string($env) || !isset(self::HOSTS[$env])) {
            throw NixiEppException::config('environment must be "production" or "ote"');
        }

        $clientId = $o['clientId'] ?? '';
        if (!is_string($clientId) || (($clientId !== '' || !$credentialsOnly) && !preg_match('/^[\x21-\x7E]{3,16}$/', $clientId))) {
            throw NixiEppException::config('clientId must be the registrar login of 3 to 16 characters given by the registry');
        }
        $password = $o['password'] ?? '';
        if (!is_string($password)) {
            throw NixiEppException::config('password must be a string');
        }
        if (!$credentialsOnly || $password !== '') {
            $len = Validate::length($password);
            if ($len > 16) {
                throw NixiEppException::config('password is longer than 16 characters. EPP (RFC 5730) allows 6 to 16, and longer ones need the Login Security extension (RFC 8807), which the .IN Registry does not offer: set a password of 6 to 16 characters in the registry console');
            }
            // RFC 5730 pwType is an XML token: no spaces at either end, no two in a row.
            if ($len < 6 || preg_match('/[\x00-\x1F\x7F]/', $password) || $password !== trim($password) || str_contains($password, '  ')) {
                throw NixiEppException::config('password must be 6 to 16 characters, without control characters, spaces at either end or two spaces in a row');
            }
        }

        foreach (['certificate', 'privateKey'] as $key) {
            if (!is_string($o[$key] ?? null) || trim($o[$key]) === '') {
                throw NixiEppException::config("$key is required: a PEM string or the path of a PEM file");
            }
        }
        $passphrase = $o['passphrase'] ?? null;
        if ($passphrase !== null && !is_string($passphrase)) {
            throw NixiEppException::config('passphrase must be a string');
        }
        $caFile = $o['caFile'] ?? null;
        if ($caFile !== null && (!is_string($caFile) || trim($caFile) === '')) {
            throw NixiEppException::config('caFile must be the path of a PEM file, or a PEM string');
        }

        $host = $o['host'] ?? null;
        if ($host !== null && (!is_string($host) || !preg_match('/^(?:[A-Za-z0-9.-]{1,253}|\[?[0-9A-Fa-f:.]{2,45}\]?)$/', $host))) {
            throw NixiEppException::config('host must be a host name or an IP address');
        }
        $port = $o['port'] ?? 700;
        if (!is_int($port) || $port < 1 || $port > 65535) {
            throw NixiEppException::config('port must be a whole number from 1 to 65535');
        }

        $timeouts = $o['timeouts'] ?? [];
        if (!is_array($timeouts)) {
            throw NixiEppException::config('timeouts must be an array: [\'connect\' => seconds, \'read\' => seconds]');
        }
        foreach (array_keys($timeouts) as $k) {
            if ($k !== 'connect' && $k !== 'read') {
                throw NixiEppException::config('timeouts takes "connect" and "read" (seconds)');
            }
        }
        $seconds = static function (string $key, float $default) use ($timeouts): float {
            $v = $timeouts[$key] ?? $default;
            if ((!is_int($v) && !is_float($v)) || $v <= 0 || $v > 600) {
                throw NixiEppException::config("timeouts.$key must be a number of seconds above 0 and at most 600");
            }
            return (float) $v;
        };

        $logger = $o['logger'] ?? null;
        if ($logger !== null && !is_callable($logger)) {
            throw NixiEppException::config('logger must be a callable that takes one array');
        }

        $prefix = $o['clTRIDPrefix'] ?? 'NIXI';
        if (!is_string($prefix) || !preg_match('/^[A-Za-z0-9_-]{1,16}$/', $prefix)) {
            throw NixiEppException::config('clTRIDPrefix must be 1 to 16 letters, digits, "_" or "-"');
        }
        $contactPrefix = $o['contactIdPrefix'] ?? '';
        if (!is_string($contactPrefix) || !preg_match('/^[A-Za-z0-9]{0,8}$/', $contactPrefix)) {
            throw NixiEppException::config('contactIdPrefix must be at most 8 letters and digits');
        }

        $docs = $o['allowDocumentationAddresses'] ?? false;
        if (!is_bool($docs)) {
            throw NixiEppException::config('allowDocumentationAddresses must be true or false');
        }
        if ($docs && $host === null) {
            throw NixiEppException::config('allowDocumentationAddresses is for a test registry: it needs a host override (the .IN Registry refuses documentation addresses as glue)');
        }

        return new self(
            $env,
            $clientId,
            Secret::of($password),
            $o['certificate'],
            Secret::of($o['privateKey']),
            $passphrase === null || $passphrase === '' ? null : Secret::of($passphrase),
            $caFile,
            $host !== null ? trim($host, '[]') : self::HOSTS[$env],
            $port,
            $host !== null,
            $seconds('connect', 10.0),
            $seconds('read', 30.0),
            $logger === null ? null : \Closure::fromCallable($logger),
            $prefix,
            strtoupper($contactPrefix),
            $docs,
        );
    }

    /**
     * Every secret a message could echo.
     *
     * @return list<string>
     */
    public function secrets(): array
    {
        return array_values(array_filter([$this->password->reveal(), $this->passphrase?->reveal() ?? ''], static fn (string $s): bool => $s !== ''));
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'environment' => $this->environment,
            'clientId' => $this->clientId,
            'password' => '***',
            'host' => $this->host,
            'port' => $this->port,
        ];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('the client options hold secrets and cannot be serialized');
    }
}
