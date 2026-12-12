<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Internal;

use AllsWeb\NixiEpp\NixiEppException;

/**
 * EPP over TLS (RFC 5734): a 4-byte big-endian length that counts itself, then the XML.
 *
 * Every frame has one deadline for the whole frame (a peer that trickles a byte at a time
 * does not get the full timeout again on every read), partial reads and writes are
 * completed, and a frame larger than MAX_FRAME is refused before its body is read.
 *
 * @internal
 */
final class Transport
{
    public const MAX_FRAME = 4194304;

    /** @param resource $socket */
    private function __construct(private $socket)
    {
    }

    /**
     * @param array<string, mixed> $ssl the "ssl" stream context options
     * @throws NixiEppException connect, timeout, server_cert, client_cert or transport
     */
    public static function open(string $host, int $port, array $ssl, float $timeout): self
    {
        $address = str_contains($host, ':') ? '[' . $host . ']' : $host;
        $context = stream_context_create(['ssl' => $ssl]);
        $warning = '';
        $errno = 0;
        $errstr = '';
        $socket = self::quiet(
            static fn () => stream_socket_client("tls://$address:$port", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context),
            $warning,
        );
        if (!is_resource($socket)) {
            $detail = self::clean(trim($errstr . ' ' . $warning . ' ' . self::openSslErrors()));
            $kind = self::classify($detail, NixiEppException::CONNECT);
            throw new NixiEppException($kind, self::explain($kind, "could not connect to $host:$port", $detail), self::retryable($kind));
        }
        return new self($socket);
    }

    /** Runs $op with PHP warnings captured into $warning instead of printed. */
    private static function quiet(callable $op, string &$warning): mixed
    {
        $warning = '';
        set_error_handler(static function (int $no, string $msg) use (&$warning): bool {
            $warning .= ($warning !== '' ? ' ' : '') . $msg;
            return true;
        });
        try {
            return $op();
        } finally {
            restore_error_handler();
        }
    }

    private static function openSslErrors(): string
    {
        $out = [];
        while (($e = openssl_error_string()) !== false) {
            $out[] = $e;
        }
        return implode(' ', $out);
    }

    /** Warnings without PHP's function prefixes or the URL. */
    private static function clean(string $detail): string
    {
        $d = preg_replace('/\b\w+\(\): /', '', $detail) ?? $detail;
        $d = preg_replace('#tls://\S+#', '', $d) ?? $d;
        return trim(preg_replace('/\s+/', ' ', $d) ?? $d);
    }

    /** The error kind a TLS or socket message stands for. */
    public static function classify(string $detail, string $fallback): string
    {
        if (preg_match('/certificate verify failed|self[- ]signed|unable to get (local )?issuer|did not match expected|peer certificate|hostname mismatch/i', $detail)) {
            return NixiEppException::SERVER_CERT;
        }
        // The registry's TLS alert about OUR certificate. Under TLS 1.3 it arrives on the first read.
        if (preg_match('/alert (unknown ca|bad certificate|certificate revoked|certificate expired|certificate unknown|certificate required|unsupported certificate|access denied)/i', $detail)) {
            return NixiEppException::CLIENT_CERT;
        }
        if (preg_match('/timed out|timeout/i', $detail)) {
            return NixiEppException::TIMEOUT;
        }
        if (preg_match('/refused|unreachable|no route|getaddrinfo|name or service|nodename|could not resolve|name resolution|network is down/i', $detail)) {
            return NixiEppException::CONNECT;
        }
        if (preg_match('/SSL|TLS|handshake|alert|crypto/i', $detail)) {
            return NixiEppException::TRANSPORT;
        }
        return $fallback;
    }

    private static function retryable(string $kind): bool
    {
        return in_array($kind, [NixiEppException::CONNECT, NixiEppException::TIMEOUT, NixiEppException::TRANSPORT], true);
    }

    private static function explain(string $kind, string $what, string $detail): string
    {
        $hint = match ($kind) {
            NixiEppException::SERVER_CERT => ' The registry\'s server certificate did not verify: check caFile (or use the bundled CA) and the host name.',
            NixiEppException::CLIENT_CERT => ' The registry refused this client certificate: it may be expired, revoked after a reissue, or for the other environment (OT&E vs production).',
            NixiEppException::TIMEOUT => ' No answer in time: check that this server\'s IP address is whitelisted in the registry console and that outbound port 700 is open.',
            NixiEppException::CONNECT => ' Check the host, DNS, outbound port 700, and that this server\'s IP address is whitelisted in the registry console.',
            default => '',
        };
        return $what . ($detail !== '' ? ': ' . $detail : '') . '.' . $hint;
    }

    /** @throws NixiEppException */
    private function failure(string $warning, string $kind, string $what): NixiEppException
    {
        $detail = self::clean($warning . ' ' . self::openSslErrors());
        $kind = self::classify($detail, $kind);
        return new NixiEppException($kind, self::explain($kind, $what, $detail), self::retryable($kind) || $kind === NixiEppException::PROTOCOL);
    }

    /**
     * Reads one frame within $seconds; returns the XML.
     *
     * @throws NixiEppException timeout, transport, client_cert or protocol
     */
    public function readFrame(float $seconds): string
    {
        $deadline = microtime(true) + $seconds;
        $header = $this->readExactly(4, $deadline);
        $total = unpack('N', $header);
        $total = is_array($total) && is_int($total[1] ?? null) ? $total[1] : -1;
        if ($total < 4) {
            throw NixiEppException::protocol("the registry sent a frame length of $total, which is impossible (it counts its own 4 header bytes)");
        }
        if ($total > self::MAX_FRAME) {
            throw NixiEppException::protocol("the registry announced a frame of $total bytes, above the limit of " . self::MAX_FRAME);
        }
        return $total === 4 ? '' : $this->readExactly($total - 4, $deadline);
    }

    private function readExactly(int $length, float $deadline): string
    {
        $buf = '';
        while (strlen($buf) < $length) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                throw new NixiEppException(NixiEppException::TIMEOUT, 'the registry did not answer in time (the session is closed; connect again)', true);
            }
            stream_set_timeout($this->socket, (int) $left, (int) (($left - (int) $left) * 1000000));
            $warning = '';
            $want = max(1, min(65536, $length - strlen($buf)));
            $chunk = self::quiet(fn () => fread($this->socket, $want), $warning);
            if (!is_string($chunk) || $chunk === '') {
                $meta = stream_get_meta_data($this->socket);
                if ($meta['timed_out']) {
                    throw new NixiEppException(NixiEppException::TIMEOUT, 'the registry did not answer in time (the session is closed; connect again)', true);
                }
                if ($warning !== '' || feof($this->socket)) {
                    throw $this->failure($warning, NixiEppException::TRANSPORT, 'the registry closed the connection');
                }
                continue;
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    /**
     * Writes one frame within $seconds.
     *
     * @throws NixiEppException
     */
    public function writeFrame(string $xml, float $seconds): void
    {
        $total = strlen($xml) + 4;
        if ($total > self::MAX_FRAME) {
            throw NixiEppException::validation("the command is $total bytes, above the EPP frame limit of " . self::MAX_FRAME);
        }
        $data = pack('N', $total) . $xml;
        $deadline = microtime(true) + $seconds;
        $written = 0;
        while ($written < $total) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                throw new NixiEppException(NixiEppException::TIMEOUT, 'the registry did not accept the command in time', true);
            }
            stream_set_timeout($this->socket, (int) $left, (int) (($left - (int) $left) * 1000000));
            $warning = '';
            $part = $written === 0 ? $data : substr($data, $written);
            $n = self::quiet(fn () => fwrite($this->socket, $part), $warning);
            if (!is_int($n) || $n <= 0) {
                $meta = stream_get_meta_data($this->socket);
                if ($meta['timed_out']) {
                    throw new NixiEppException(NixiEppException::TIMEOUT, 'the registry did not accept the command in time', true);
                }
                throw $this->failure($warning, NixiEppException::TRANSPORT, 'could not write to the registry connection');
            }
            $written += $n;
        }
    }

    /**
     * True when the registry has closed the connection, or sent something no command asked for:
     * either way nothing more may be sent on it. Waits for nothing.
     */
    public function peerClosed(): bool
    {
        if (!is_resource($this->socket)) {
            return true;
        }
        $warning = '';
        $socket = $this->socket;
        $ready = self::quiet(static function () use ($socket): int|false {
            $r = [$socket];
            $w = null;
            $e = null;
            return stream_select($r, $w, $e, 0, 0);
        }, $warning);
        if ($ready === false) {
            return true;
        }
        if ($ready === 0) {
            return false;
        }
        // Readable while no command waits: a close, a TLS record without data (a session
        // ticket), or data nobody asked for (the session is then out of step).
        stream_set_blocking($socket, false);
        try {
            $chunk = self::quiet(static fn () => fread($socket, 1), $warning);
            if (is_string($chunk) && $chunk !== '') {
                return true;
            }
            return $warning !== '' || feof($socket);
        } finally {
            if (is_resource($socket)) {
                stream_set_blocking($socket, true);
            }
        }
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            $w = '';
            self::quiet(fn () => fclose($this->socket), $w);
        }
    }
}
