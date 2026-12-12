<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp;

use AllsWeb\NixiEpp\Command\ContactCommands;
use AllsWeb\NixiEpp\Command\DomainCommands;
use AllsWeb\NixiEpp\Command\HostCommands;
use AllsWeb\NixiEpp\Command\PollCommands;
use AllsWeb\NixiEpp\Internal\Credentials;
use AllsWeb\NixiEpp\Internal\Options;
use AllsWeb\NixiEpp\Internal\Secret;
use AllsWeb\NixiEpp\Internal\Session;
use AllsWeb\NixiEpp\Result\HealthReport;
use AllsWeb\NixiEpp\Result\Result;

/**
 * EPP client for the .IN Registry (NIXI), whose EPP platform Tucows Registry Services operates.
 *
 * One client is one EPP session: connect() once, send many commands, close(). Creating the
 * client opens nothing; connect() checks the certificate and key offline first, then opens
 * TLS (always verified, TLS 1.2 or newer, with your client certificate), reads the greeting
 * and logs in.
 *
 *     $client = new NixiEppClient([
 *         'environment' => 'ote',
 *         'clientId' => 'example_in',
 *         'password' => getenv('NIXI_EPP_PASSWORD'),
 *         'certificate' => '/etc/nixi-epp/client.crt',
 *         'privateKey' => '/etc/nixi-epp/client.key',
 *     ]);
 *     $client->connect();
 *     $client->domain->check(['example.in']);
 *     $client->close();
 */
final class NixiEppClient
{
    public const VERSION = '1.0.0';

    /** The fee extension (draft-brown-epp-fees-04) the registry offers. */
    public const EXT_FEE = 'urn:ietf:params:xml:ns:fee-0.7';
    public const EXT_SECDNS = 'urn:ietf:params:xml:ns:secDNS-1.1';
    public const EXT_RGP = 'urn:ietf:params:xml:ns:rgp-1.0';
    /** The IDN table extension (draft-ietf-eppext-idnmap-02). */
    public const EXT_IDN = 'urn:ietf:params:xml:ns:idn-1.0';

    private const UPPER = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private const LOWER = 'abcdefghijklmnopqrstuvwxyz';
    private const DIGITS = '0123456789';
    private const SPECIAL = '!=+-';

    /** Domain commands: check, info, create, renew, update, delete, transfers, restore, and helpers. */
    public readonly DomainCommands $domain;
    /** Contact commands: check, info, create, update, delete. */
    public readonly ContactCommands $contact;
    /** Host (name server) commands: check, info, create, update, delete. */
    public readonly HostCommands $host;
    /** The message queue: request, ack. */
    public readonly PollCommands $poll;

    private readonly Session $session;
    private bool $inSession = false;

    /**
     * @param array<string, mixed> $options
     *        environment ('production' or 'ote'), clientId, password, certificate and privateKey (each a
     *        PEM string or a file path) are required; passphrase, caFile, host, port, timeouts
     *        (['connect' => 10, 'read' => 30], seconds), logger (callable taking one array), clTRIDPrefix
     *        and contactIdPrefix (up to 8 letters and digits, starts the ids contact create() generates)
     *        are optional. host and port are for tests, and a host override needs caFile.
     * @throws NixiEppException config, when an option is missing or wrong (nothing is opened)
     */
    public function __construct(#[\SensitiveParameter] array $options)
    {
        $this->session = new Session(Options::from($options));
        $this->host = new HostCommands($this->session);
        $this->domain = new DomainCommands($this->session, $this->host);
        $this->contact = new ContactCommands($this->session);
        $this->poll = new PollCommands($this->session);
    }

    /**
     * Checks the credentials, opens TLS, reads the greeting and logs in.
     *
     * @throws NixiEppException config, client_cert, server_cert, connect, timeout, transport, protocol or auth
     */
    public function connect(): Greeting
    {
        return $this->session->connect();
    }

    /**
     * Changes the EPP login password: logs in again with <newPW> (closing an open session first),
     * and keeps the session open. Returns the login's result. Later connects use the new password;
     * store it, because the old one stops working.
     *
     * @param string $newPassword 6 to 16 characters, not the current password
     * @throws NixiEppException validation, or what connect() throws
     */
    public function changePassword(#[\SensitiveParameter] string $newPassword): Result
    {
        $len = \AllsWeb\NixiEpp\Internal\Validate::length($newPassword);
        if ($len > 16) {
            throw NixiEppException::validation('the new password is longer than 16 characters. EPP (RFC 5730) allows 6 to 16, and longer ones need the Login Security extension (RFC 8807), which the .IN Registry does not offer');
        }
        if ($len < 6 || preg_match('/[\x00-\x1F\x7F]/', $newPassword) || $newPassword !== trim($newPassword) || str_contains($newPassword, '  ')) {
            throw NixiEppException::validation('the new password must be 6 to 16 characters, without control characters, spaces at either end or two spaces in a row');
        }
        if ($this->session->isPassword($newPassword)) {
            throw NixiEppException::validation('the new password must differ from the current one');
        }
        $this->session->close();
        try {
            $this->session->connect(Secret::of($newPassword));
        } catch (NixiEppException $e) {
            if (in_array($e->kind, [NixiEppException::TIMEOUT, NixiEppException::TRANSPORT, NixiEppException::PROTOCOL], true)) {
                throw new NixiEppException($e->kind, $e->getMessage() . ' The registry may or may not have changed the password: if the current password is refused at the next connect(), the new one is in force.', $e->retryable, $e->eppCode, $e->clTRID, $e->svTRID, $e->reasons, $e);
            }
            throw $e;
        }
        return $this->session->loginResult ?? new Result(1000, '', null, null);
    }

    /** Logs out (when the session is in step) and closes. Never throws; calling it twice is fine. */
    public function close(): void
    {
        $this->session->close();
    }

    /**
     * Runs $fn inside a session: connect, $fn($client), close, even when $fn throws.
     *
     * @template T
     * @param callable(self): T $fn
     * @return T
     */
    public function withSession(callable $fn): mixed
    {
        if ($this->inSession) {
            throw NixiEppException::config('withSession() cannot be nested: this client is already inside withSession(); use the client you were given directly');
        }
        $this->inSession = true;
        try {
            $this->connect();
            try {
                $out = $fn($this);
            } catch (\Throwable $e) {
                $this->close();
                throw $e;
            }
            $this->close();
            return $out;
        } finally {
            $this->inSession = false;
        }
    }

    /** Sends <hello> and returns the greeting. Keeps an idle session alive (the registry ends it after 30 s). */
    public function hello(): Greeting
    {
        return $this->session->hello();
    }

    /**
     * Proves the registry answers and the login works: connects when needed, sends <hello>, and
     * returns the greeting with the timings. A session health() opened is closed again.
     */
    public function health(): HealthReport
    {
        $start = hrtime(true);
        $opened = !$this->session->isOpen();
        if ($opened) {
            $this->connect();
        }
        try {
            $h = hrtime(true);
            $greeting = $this->hello();
            $helloMs = round((hrtime(true) - $h) / 1e6, 3);
        } finally {
            if ($opened) {
                $this->close();
            }
        }
        return new HealthReport(
            $greeting,
            $opened ? $this->session->loginCode : null,
            $this->session->connectMs,
            $this->session->loginMs,
            $helloMs,
            round((hrtime(true) - $start) / 1e6, 3),
        );
    }

    /** True while the session is logged in and in step. */
    public function isConnected(): bool
    {
        return $this->session->isOpen();
    }

    /** The last greeting (from connect() or hello()), or null before the first connect(). */
    public function greeting(): ?Greeting
    {
        return $this->session->greeting();
    }

    /**
     * Checks the certificate, key and CA offline, without connecting. Takes the same options as
     * the constructor; clientId and password are optional here.
     *
     * @param array<string, mixed> $options
     * @param ?int $now Unix time to check against (default: now)
     * @throws NixiEppException config, when an option itself is wrong
     */
    public static function checkCredentials(#[\SensitiveParameter] array $options, ?int $now = null): CredentialReport
    {
        return Credentials::inspect(Options::from($options, true), $now ?? time())->report;
    }

    /**
     * A random auth code from a cryptographically secure source, with at least one upper-case
     * letter, lower-case letter, digit and one of ! = + -.
     */
    public static function generateAuthCode(int $length = 16): string
    {
        if ($length < 8 || $length > 64) {
            throw NixiEppException::validation('the auth code length must be from 8 to 64');
        }
        $all = self::UPPER . self::LOWER . self::DIGITS . self::SPECIAL;
        $chars = [self::pick(self::UPPER), self::pick(self::LOWER), self::pick(self::DIGITS), self::pick(self::SPECIAL)];
        while (count($chars) < $length) {
            $chars[] = self::pick($all);
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }
        return implode('', $chars);
    }

    /**
     * A random contact id: the prefix in upper case, "_", then random upper-case letters and digits,
     * at most 16 characters (EPP's limit), for example EXAMPLE_7K2Q9ZBD. Without a prefix: 12 random
     * characters. Use your registrar's own prefix so ids never collide with another registrar's.
     *
     * @param string $prefix at most 8 letters and digits
     */
    public static function generateContactId(string $prefix = ''): string
    {
        $p = strtoupper($prefix);
        if (!preg_match('/^[A-Z0-9]{0,8}$/', $p)) {
            throw NixiEppException::validation('the contact id prefix must be at most 8 letters and digits');
        }
        $room = $p === '' ? 12 : min(10, 16 - strlen($p) - 1);
        $tail = '';
        for ($i = 0; $i < $room; $i++) {
            $tail .= self::pick(self::UPPER . self::DIGITS);
        }
        return $p === '' ? $tail : $p . '_' . $tail;
    }

    private static function pick(string $set): string
    {
        return $set[random_int(0, strlen($set) - 1)];
    }

    /** Logs out and closes a session left open. */
    public function __destruct()
    {
        try {
            $this->session->close();
        } catch (\Throwable) {
            // Never throw from a destructor.
        }
    }

    public function __clone()
    {
        throw new \LogicException('a NixiEppClient cannot be cloned: create one client per session');
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('a NixiEppClient holds a connection and secrets and cannot be serialized');
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['connected' => $this->isConnected(), 'greeting' => $this->greeting()];
    }
}
