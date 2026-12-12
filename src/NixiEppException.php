<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp;

/**
 * The one error this library throws.
 *
 * Read `$kind` to decide what to do and `$retryable` to decide whether trying again can help.
 * The message never holds a password, an auth code or key material, even when the registry
 * echoes one back.
 */
final class NixiEppException extends \RuntimeException
{
    /** Bad options or files (certificate, key, CA). Fix the configuration. */
    public const CONFIG = 'config';
    /** The registry refused our client certificate during the TLS handshake. */
    public const CLIENT_CERT = 'client_cert';
    /** The registry's server certificate did not verify (CA, expiry, host name). */
    public const SERVER_CERT = 'server_cert';
    /** The TCP connection failed (refused, unreachable, DNS, or this IP is not whitelisted). */
    public const CONNECT = 'connect';
    /** The registry did not answer in time. */
    public const TIMEOUT = 'timeout';
    /** The connection broke while reading or writing. */
    public const TRANSPORT = 'transport';
    /** The answer could not be trusted (bad frame, wrong clTRID, not EPP). The session is dead. */
    public const PROTOCOL = 'protocol';
    /** The registry refused the login (wrong client ID, password or certificate). */
    public const AUTH = 'auth';
    /** The registry answered the command with an error result (EPP code 2000 or higher). */
    public const COMMAND = 'command';
    /** A value was refused before anything was sent. */
    public const VALIDATION = 'validation';

    /**
     * @param list<string> $reasons extra reasons the registry gave (already masked)
     */
    public function __construct(
        public readonly string $kind,
        string $message,
        public readonly bool $retryable = false,
        public readonly ?int $eppCode = null,
        public readonly ?string $clTRID = null,
        public readonly ?string $svTRID = null,
        public readonly array $reasons = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $eppCode ?? 0, $previous);
        // The arguments of every call on the stack are dropped from this exception's trace and
        // from the traces of the exceptions it wraps: they can hold a password, a passphrase, a
        // key or an auth code, and #[\SensitiveParameter] hides them only from PHP 8.2 on.
        for ($t = $this; $t !== null; $t = $t->getPrevious()) {
            self::withoutArguments($t);
        }
    }

    /**
     * Drops the call arguments from a throwable's stack trace.
     *
     * @internal
     */
    public static function withoutArguments(\Throwable $t): void
    {
        // Every Throwable is an Exception or an Error; each keeps its trace in a private "trace".
        $class = $t instanceof \Exception ? \Exception::class : \Error::class;
        $property = new \ReflectionProperty($class, 'trace');
        $trace = $property->getValue($t);
        if (!is_array($trace)) {
            return;
        }
        $clean = [];
        foreach ($trace as $frame) {
            if (is_array($frame)) {
                unset($frame['args']);
            }
            $clean[] = $frame;
        }
        $property->setValue($t, $clean);
    }

    /** RFC 5730 §3: only 2400 (command failed) and 2500–2502 (session ended by the server) can pass on a retry. */
    public static function isRetryableEppCode(int $code): bool
    {
        return $code === 2400 || ($code >= 2500 && $code <= 2502);
    }

    /** @internal */
    public static function config(string $message): self
    {
        return new self(self::CONFIG, $message);
    }

    /** @internal */
    public static function validation(string $message): self
    {
        return new self(self::VALIDATION, $message);
    }

    /** @internal */
    public static function protocol(string $message, ?string $clTRID = null): self
    {
        return new self(self::PROTOCOL, $message, true, null, $clTRID);
    }
}
