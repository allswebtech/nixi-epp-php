<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Internal;

use AllsWeb\NixiEpp\Greeting;
use AllsWeb\NixiEpp\NixiEppException;
use AllsWeb\NixiEpp\Result\Result;

/**
 * One EPP session: connect, greeting, login, commands, logout, close.
 *
 * "In step" means every command so far got its own answer. A timeout, a broken frame, an
 * answer with another clTRID, or a 2500–2502 result takes the session out of step: from then
 * on nothing more is sent on this connection, not even <logout>, because a late answer could
 * be read as the answer to the next command. A session in step always ends with <logout>.
 *
 * @internal
 */
final class Session
{
    /** Object namespaces this library uses. */
    private const OBJECTS = [Xml::NS_DOMAIN, Xml::NS_CONTACT, Xml::NS_HOST];
    /** Extensions this library uses; login asks only for those the greeting offers. */
    private const EXTENSIONS = [Xml::NS_SECDNS, Xml::NS_RGP, Xml::NS_IDN, Xml::NS_FEE];

    private ?Transport $transport = null;
    private bool $loggedIn = false;
    private bool $inStep = false;
    private int $seq = 0;
    private ?Greeting $greeting = null;
    /** @var list<string> */
    private array $extensions = [];
    /** The login password; changePassword() replaces it after the registry accepted the new one. */
    private Secret $password;
    public float $connectMs = 0.0;
    public float $loginMs = 0.0;
    public ?int $loginCode = null;
    /** The login's result (code, message, ids). */
    public ?Result $loginResult = null;
    /** True while a command waits for its answer: nothing else may use the connection then. */
    private bool $busy = false;

    public function __construct(private readonly Options $o)
    {
        $this->password = $o->password;
    }

    public function clientId(): string
    {
        return $this->o->clientId;
    }

    public function documentationAddressesAllowed(): bool
    {
        return $this->o->allowDocumentationAddresses;
    }

    public function contactIdPrefix(): string
    {
        return $this->o->contactIdPrefix;
    }

    public function greeting(): ?Greeting
    {
        return $this->greeting;
    }

    /** Logged in, in step, connection open. */
    public function isOpen(): bool
    {
        return $this->transport !== null && $this->loggedIn && $this->inStep && !$this->transport->peerClosed();
    }

    /** Whether this is the current login password (compared in constant time). */
    public function isPassword(#[\SensitiveParameter] string $password): bool
    {
        return $this->password->equals($password);
    }

    /** @param ?Secret $newPassword sent as <newPW>: the registry changes the password at this login */
    public function connect(?Secret $newPassword = null): Greeting
    {
        if ($this->busy) {
            throw NixiEppException::config('connect() refused: the client is busy with another command');
        }
        if ($this->isOpen()) {
            throw NixiEppException::config('already connected: call close() before connect()');
        }
        // A session out of step (or closed by the registry) is dropped without <logout>.
        $this->drop();

        $credentials = Credentials::inspect($this->o, time());
        $report = $credentials->report;
        foreach ($report->warnings as $w) {
            $this->log(['type' => 'warning', 'message' => $w]);
        }
        if (!$report->ok()) {
            throw NixiEppException::config('not connecting: ' . implode('; ', $report->problems));
        }

        $temp = [];
        $file = static function (?string $path, ?string $pem) use (&$temp): ?string {
            if ($path !== null || $pem === null) {
                return $path;
            }
            // OpenSSL in PHP reads certificates and keys from files only: a PEM string goes to a
            // private (0600) temporary file for the handshake and is deleted right after it.
            $tmp = tempnam(sys_get_temp_dir(), 'nixiepp');
            if ($tmp === false || !chmod($tmp, 0600) || file_put_contents($tmp, $pem) !== strlen($pem)) {
                throw NixiEppException::config('could not write a private temporary file for the PEM string: pass a file path instead');
            }
            $temp[] = $tmp;
            return $tmp;
        };

        $start = hrtime(true);
        $emptyCaDir = null;
        try {
            $emptyCaDir = self::emptyDirectory();
            $ssl = self::sslOptions(
                $this->o,
                (string) $file($credentials->caPath, $credentials->caPem),
                (string) $file($credentials->certPath, $credentials->certPem),
                (string) $file($credentials->keyPath, $credentials->keyPem),
                $emptyCaDir,
            );
            $transport = Transport::open($this->o->host, $this->o->port, $ssl, $this->o->connectTimeout);
        } finally {
            foreach ($temp as $tmp) {
                @unlink($tmp);
            }
            if ($emptyCaDir !== null) {
                @rmdir($emptyCaDir);
            }
        }

        $this->transport = $transport;
        $this->inStep = true;
        try {
            $greeting = Response::greeting($transport->readFrame($this->o->readTimeout));
            $this->greeting = $greeting;
            $this->connectMs = self::ms($start);
            $this->log(['type' => 'connect', 'host' => $this->o->host, 'port' => $this->o->port, 'ms' => $this->connectMs, 'message' => $greeting->serverId]);
            $this->login($greeting, $newPassword);
        } catch (\Throwable $e) {
            $this->drop();
            NixiEppException::withoutArguments($e);
            throw $e;
        }
        return $greeting;
    }

    /**
     * A new, empty, private directory for the TLS "capath" option. Without it PHP fills capath from
     * php.ini (openssl.capath, often the system's CA folder), and every CA there would be trusted
     * besides the configured one: a server those CAs signed would receive the login password.
     */
    private static function emptyDirectory(): string
    {
        for ($i = 0; $i < 5; $i++) {
            $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'nixiepp-noca-' . bin2hex(random_bytes(8));
            if (@mkdir($dir, 0700)) {
                return $dir;
            }
        }
        throw NixiEppException::config('could not create a private temporary directory for the TLS options: check that sys_get_temp_dir() is writable');
    }

    /**
     * The TLS options: the server is always verified (CA, expiry, host name), TLS 1.2 or 1.3 only,
     * SNI on, our client certificate presented. There is no option to turn verification off. Only
     * $caFile is trusted: capath is an empty directory, so php.ini's openssl.capath adds nothing.
     *
     * @return array<string, mixed>
     */
    public static function sslOptions(Options $o, string $caFile, string $certFile, string $keyFile, string $emptyCaDir): array
    {
        $ssl = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => $o->host,
            'SNI_enabled' => true,
            'disable_compression' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            'cafile' => $caFile,
            'capath' => $emptyCaDir,
            'local_cert' => $certFile,
            'local_pk' => $keyFile,
        ];
        if ($o->passphrase !== null) {
            $ssl['passphrase'] = $o->passphrase->reveal();
        }
        return $ssl;
    }

    private function login(Greeting $g, ?Secret $newPassword): void
    {
        $objects = $g->objURIs === [] ? self::OBJECTS : array_values(array_intersect(self::OBJECTS, $g->objURIs));
        $extensions = array_values(array_intersect(self::EXTENSIONS, $g->extURIs));
        $inner = '<login>' . Xml::el('clID', $this->o->clientId) . Xml::el('pw', $this->password->reveal())
            . ($newPassword !== null ? Xml::el('newPW', $newPassword->reveal()) : '')
            . '<options><version>1.0</version><lang>en</lang></options><svcs>'
            . Xml::each('objURI', $objects === [] ? self::OBJECTS : $objects)
            . ($extensions !== [] ? '<svcExtension>' . Xml::each('extURI', $extensions) . '</svcExtension>' : '')
            . '</svcs></login>';
        $start = hrtime(true);
        try {
            $res = $this->run('login', $inner, '', $newPassword !== null ? [$newPassword->reveal()] : [], true);
        } catch (NixiEppException $e) {
            if ($e->kind === NixiEppException::COMMAND && in_array($e->eppCode, [2200, 2201, 2501], true)) {
                throw new NixiEppException(
                    NixiEppException::AUTH,
                    $e->getMessage() . '. Check clientId and password, and that the certificate was issued for this clientId. Do not retry in a loop: repeated failed logins can lock the account.',
                    false,
                    $e->eppCode,
                    $e->clTRID,
                    $e->svTRID,
                    $e->reasons,
                );
            }
            throw $e;
        }
        $this->loginMs = self::ms($start);
        $this->loginCode = $res->code;
        $this->loginResult = $res->result();
        $this->loggedIn = true;
        if ($newPassword !== null) {
            $this->password = $newPassword;
        }
        $this->extensions = $extensions;
    }

    public function hasExtension(string $uri): bool
    {
        return in_array($uri, $this->extensions, true);
    }

    /** @throws NixiEppException validation */
    public function requireExtension(string $uri, string $what): void
    {
        if ($this->transport !== null && $this->loggedIn && !$this->hasExtension($uri)) {
            throw NixiEppException::validation("$what needs the EPP extension $uri, which the registry did not offer in this session's greeting");
        }
    }

    private function nextClTRID(): string
    {
        $this->seq++;
        return $this->o->clTRIDPrefix . '-' . base_convert((string) intdiv(hrtime(true), 1000000), 10, 36)
            . '-' . base_convert((string) $this->seq, 10, 36) . '-' . bin2hex(random_bytes(3));
    }

    private static function ms(int|float $start): float
    {
        return round((hrtime(true) - $start) / 1e6, 3);
    }

    /**
     * Sends one command and reads its answer. A result of 2000 or more throws `command`.
     *
     * @param string $command for messages and the log, for example "domain:create"
     * @param string $inner the XML inside <command>, built with Xml::esc()
     * @param string $extension the XML inside <extension>, or ''
     * @param list<string> $secrets values in this command that must never be shown (auth codes)
     */
    public function run(string $command, string $inner, string $extension = '', array $secrets = [], bool $beforeLogin = false): Response
    {
        if ($this->transport === null) {
            throw NixiEppException::config("$command not sent: call connect() first");
        }
        if (!$this->inStep) {
            throw NixiEppException::protocol("$command not sent: the session is out of step (after a timeout, a broken answer or a session-ending result); call connect() again");
        }
        if (!$this->loggedIn && !$beforeLogin) {
            throw NixiEppException::config("$command not sent: the session is not logged in; call connect()");
        }
        if ($this->busy) {
            throw NixiEppException::config("$command not sent: the client is busy with another command (a logger or signal handler must not send commands on the same client)");
        }
        $this->refuseIfClosed($command);
        $this->busy = true;
        try {
            return $this->send($this->transport, $command, $inner, $extension, $secrets);
        } finally {
            $this->busy = false;
        }
    }

    /** @param list<string> $secrets */
    private function send(Transport $transport, string $command, string $inner, string $extension, array $secrets): Response
    {
        $clTRID = $this->nextClTRID();
        $xml = Xml::command($inner, $extension, $clTRID);
        $secrets = [...$this->o->secrets(), $this->password->reveal(), ...$secrets];
        $start = hrtime(true);
        $raw = null;
        try {
            $transport->writeFrame($xml, $this->o->readTimeout);
            $raw = $transport->readFrame($this->o->readTimeout);
            $res = Response::parse($raw);
        } catch (\Throwable $e) {
            if (!$e instanceof NixiEppException || $e->kind !== NixiEppException::VALIDATION) {
                // Nothing more may be sent: the answer to this command may still arrive.
                $this->inStep = false;
            }
            if (!$e instanceof NixiEppException) {
                NixiEppException::withoutArguments($e);
                throw $e;
            }
            $err = new NixiEppException($e->kind, Mask::text($command . ': ' . $e->getMessage(), $secrets), $e->retryable, $e->eppCode, $clTRID, null, [], $e);
            $this->logError($command, $clTRID, $err, $xml, $raw, $secrets, $start);
            throw $err;
        }

        // RFC 5730 §2.6: the answer echoes the command's clTRID. Another one, or none, cannot be
        // trusted as this command's answer: reading it so could turn a failed create into a success.
        if ($res->clTRID !== $clTRID) {
            $this->inStep = false;
            $got = $res->clTRID === null ? 'no clTRID' : 'clTRID "' . Validate::clip($res->clTRID) . '"';
            // The error carries the answer's own clTRID (none, here), never the one we sent.
            $err = NixiEppException::protocol("$command: the answer carries $got instead of \"$clTRID\"; the session is out of step and was not used further", $res->clTRID);
            $this->logError($command, $clTRID, $err, $xml, $raw, $secrets, $start);
            throw $err;
        }
        if ($res->code >= 2500 && $res->code <= 2502) {
            // The registry ends the session itself.
            $this->inStep = false;
            $this->loggedIn = false;
        }
        if ($this->o->logger !== null) {
            $this->log([
                'type' => 'command',
                'command' => $command,
                'clTRID' => $clTRID,
                'svTRID' => $res->svTRID,
                'code' => $res->code,
                'ms' => self::ms($start),
                'request' => Mask::text(Mask::xml($xml), $secrets),
                'response' => Mask::text(Mask::xml($raw), $secrets),
            ]);
        }
        if ($res->code >= 2000) {
            $reasons = array_map(static fn (string $r): string => Mask::text($r, $secrets), $res->reasons);
            $text = $command . ' failed: ' . Mask::text($res->message !== '' ? $res->message : 'error', $secrets)
                . ($reasons !== [] ? ' (' . implode('; ', $reasons) . ')' : '') . " [EPP {$res->code}]";
            throw new NixiEppException(NixiEppException::COMMAND, $text, NixiEppException::isRetryableEppCode($res->code), $res->code, $res->clTRID, $res->svTRID, $reasons);
        }
        return $res;
    }

    /** @param list<string> $secrets */
    private function logError(string $command, string $clTRID, NixiEppException $e, string $xml, ?string $raw, array $secrets, int|float $start): void
    {
        if ($this->o->logger === null) {
            return;
        }
        $this->log([
            'type' => 'error',
            'command' => $command,
            'clTRID' => $clTRID,
            'kind' => $e->kind,
            'message' => $e->getMessage(),
            'ms' => self::ms($start),
            'request' => Mask::text(Mask::xml($xml), $secrets),
            'response' => $raw === null ? null : Mask::text(Mask::xml($raw), $secrets),
        ]);
    }

    /** <hello>: keeps the session alive (the registry ends idle sessions after 30 seconds). */
    public function hello(): Greeting
    {
        if ($this->transport === null || !$this->loggedIn) {
            throw NixiEppException::config('hello not sent: call connect() first');
        }
        if (!$this->inStep) {
            throw NixiEppException::protocol('hello not sent: the session is out of step; call connect() again');
        }
        if ($this->busy) {
            throw NixiEppException::config('hello not sent: the client is busy with another command (a logger or signal handler must not send commands on the same client)');
        }
        $this->refuseIfClosed('hello');
        $start = hrtime(true);
        $raw = null;
        $this->busy = true;
        try {
            $this->transport->writeFrame(Xml::hello(), $this->o->readTimeout);
            $raw = $this->transport->readFrame($this->o->readTimeout);
            $greeting = Response::greeting($raw);
        } catch (\Throwable $e) {
            $this->inStep = false;
            if ($e instanceof NixiEppException) {
                $this->log(['type' => 'error', 'command' => 'hello', 'kind' => $e->kind, 'message' => $e->getMessage(), 'ms' => self::ms($start)]);
            }
            throw $e;
        } finally {
            $this->busy = false;
        }
        $this->greeting = $greeting;
        if ($this->o->logger !== null) {
            $this->log(['type' => 'command', 'command' => 'hello', 'ms' => self::ms($start), 'request' => Xml::hello(), 'response' => Mask::xml($raw)]);
        }
        return $greeting;
    }

    /** <logout> when in step, then close. Never throws; safe to call twice. */
    public function close(): void
    {
        if ($this->transport === null || $this->busy) {
            return;
        }
        $loggedOut = false;
        if ($this->loggedIn && $this->inStep) {
            try {
                $this->run('logout', '<logout/>');
                $loggedOut = true;
            } catch (\Throwable) {
                // The session ends either way.
            }
        }
        $this->drop();
        $this->log(['type' => 'close', 'message' => $loggedOut ? 'logged out and closed' : 'closed without logout']);
    }

    /** Nothing is sent on a connection the registry has closed (for example after 30 idle seconds). */
    private function refuseIfClosed(string $command): void
    {
        if ($this->transport !== null && $this->transport->peerClosed()) {
            $this->inStep = false;
            throw NixiEppException::protocol("$command not sent: the session ended (the registry closed the connection; it ends a session after 30 seconds without a command, and hello() keeps one open). Call connect() again.");
        }
    }

    /** Closes the connection without sending anything. */
    private function drop(): void
    {
        $this->transport?->close();
        $this->transport = null;
        $this->loggedIn = false;
        $this->inStep = false;
        $this->extensions = [];
    }

    /** @param array<string, mixed> $event */
    private function log(array $event): void
    {
        if ($this->o->logger === null) {
            return;
        }
        try {
            ($this->o->logger)($event);
        } catch (\Throwable) {
            // A failing logger must never break or desynchronise the session.
        }
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'clientId' => $this->o->clientId,
            'host' => $this->o->host,
            'port' => $this->o->port,
            'loggedIn' => $this->loggedIn,
            'inStep' => $this->inStep,
            'password' => '***',
        ];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('a session holds secrets and a connection, and cannot be serialized');
    }
}
