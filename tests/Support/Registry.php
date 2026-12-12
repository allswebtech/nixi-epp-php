<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Tests\Support;

use AllsWeb\NixiEpp\NixiEppClient;

/** Starts a fake registry process on 127.0.0.1 and builds clients for it. */
final class Registry
{
    public const PASSWORD = 'Secret-Pass1';
    /** The second registrar account (other_in), for transfers between accounts. */
    public const CLIENT_ID_B = 'other_in';
    public const PASSWORD_B = 'Other-Pass-2';

    /** @var resource */
    private $process;
    /** @var array<int, resource> */
    private array $pipes;
    public readonly int $port;
    public readonly string $state;

    /** @param array{ext?: list<string>, tls12?: bool, cert?: string, idle?: float, seed?: string} $opts */
    public function __construct(array $opts = [])
    {
        $this->state = Files::tempDir('registry');
        $cmd = [PHP_BINARY, __DIR__ . '/fake-registry-server.php',
            '--cert', Certs::path($opts['cert'] ?? 'server'), '--key', Certs::path('serverKey'), '--ca', Certs::path('clientCa'),
            '--state', $this->state, '--clid', Certs::CLIENT_ID, '--pw', self::PASSWORD,
            '--clid2=' . self::CLIENT_ID_B, '--pw2=' . self::PASSWORD_B];
        if (isset($opts['idle'])) {
            $cmd[] = '--idle=' . $opts['idle'];
        }
        if (isset($opts['seed'])) {
            $cmd[] = '--seed=' . $opts['seed'];
        }
        if (isset($opts['ext'])) {
            $cmd[] = '--ext=' . implode(',', $opts['ext']);
        }
        if (!empty($opts['tls12'])) {
            $cmd[] = '--tls12';
        }
        $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $this->state . '/stderr.log', 'a']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('cannot start the fake registry');
        }
        $this->process = $process;
        $this->pipes = $pipes;
        stream_set_timeout($pipes[1], 20);
        $line = (string) fgets($pipes[1]);
        if (!preg_match('/^PORT (\d+)/', $line, $m)) {
            throw new \RuntimeException('the fake registry did not start: ' . $line . @file_get_contents($this->state . '/stderr.log'));
        }
        $this->port = (int) $m[1];
    }

    public function __destruct()
    {
        $this->stop();
    }

    public function stop(): void
    {
        if (is_resource($this->pipes[0] ?? null)) {
            fclose($this->pipes[0]);
        }
        if (is_resource($this->process)) {
            $deadline = microtime(true) + 3;
            while (microtime(true) < $deadline && proc_get_status($this->process)['running']) {
                usleep(20000);
            }
            if (proc_get_status($this->process)['running']) {
                proc_terminate($this->process);
            }
            proc_close($this->process);
        }
    }

    /**
     * Client options for this registry; $over replaces keys.
     *
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    public function options(array $over = []): array
    {
        return array_merge([
            'environment' => 'ote',
            'clientId' => Certs::CLIENT_ID,
            'password' => self::PASSWORD,
            'certificate' => Certs::path('client'),
            'privateKey' => Certs::path('clientKey'),
            'caFile' => Certs::path('serverCa'),
            'host' => '127.0.0.1',
            'port' => $this->port,
            'timeouts' => ['connect' => 5, 'read' => 5],
        ], $over);
    }

    /**
     * Options for the second account (other_in, certificate with that common name).
     *
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    public function optionsB(array $over = []): array
    {
        return $this->options(array_merge(['clientId' => self::CLIENT_ID_B, 'password' => self::PASSWORD_B, 'certificate' => Certs::path('clientOtherCn')], $over));
    }

    /** @param array<string, mixed> $over */
    public function client(array $over = []): NixiEppClient
    {
        return new NixiEppClient($this->options($over));
    }

    /** Queues directives for the next commands. @param list<array<string, mixed>> $directives */
    public function steer(array $directives): void
    {
        file_put_contents($this->state . '/control.json', json_encode($directives));
    }

    /** @return list<array{command: string, xml: string}> every frame received so far */
    public function log(): array
    {
        $file = $this->state . '/log.jsonl';
        if (!is_file($file)) {
            return [];
        }
        $out = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $out[] = json_decode($line, true);
        }
        return $out;
    }

    /** @return list<string> command names received so far */
    public function commands(): array
    {
        return array_column($this->log(), 'command');
    }

    public function clearLog(): void
    {
        @unlink($this->state . '/log.jsonl');
    }
}
