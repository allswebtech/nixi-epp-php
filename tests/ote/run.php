<?php

/**
 * OT&E live suite: OPT-IN, against a real OT&E account only (never production, never in CI).
 *
 *   php tests/ote/run.php      (configuration from environment variables; see README.md, "OT&E live suite")
 *
 * Needs PHP 8.1+ with openssl and dom, and nothing else: no Composer, no vendor/ folder. It writes
 * report.json (one entry per step) and transcript.log (every command and answer, passwords and auth
 * codes masked by the library) into NIXI_OTE_OUT, and exits 1 when a step failed, 2 when it refused
 * to start.
 */

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Tests\Ote;

use AllsWeb\NixiEpp\Greeting;
use AllsWeb\NixiEpp\Internal\Validate;
use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\NixiEppException;
use AllsWeb\NixiEpp\Result\Result;

error_reporting(E_ALL);

function die_(string $message, int $code = 2): never
{
    fwrite(STDERR, "OT&E suite: $message\n");
    exit($code);
}

if (PHP_VERSION_ID < 80100) {
    die_('PHP 8.1 or later is needed, this is ' . PHP_VERSION);
}
foreach (['openssl', 'dom'] as $ext) {
    if (!extension_loaded($ext)) {
        die_("the PHP extension $ext is needed");
    }
}

// A tiny PSR-4 autoloader: the suite runs from a plain copy of the repository, without Composer.
spl_autoload_register(static function (string $class): void {
    $prefix = 'AllsWeb\\NixiEpp\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = dirname(__DIR__, 2) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

const PRODUCTION_HOST = 'epp.nixiregistry.in';
const OTE_HOST = 'epp.ote.nixiregistry.in';
const MAX_OPEN = 4;

/** One registrar account from NIXI_OTE_<label>_*. @return array{label: string, id: string, password: string, cert: string, key: string, passphrase: ?string} */
function account(string $label): array
{
    $v = static fn (string $k): string => (string) getenv("NIXI_OTE_{$label}_$k");
    $missing = array_values(array_filter(['CLIENT_ID', 'PASSWORD', 'CERT', 'KEY'], static fn (string $k): bool => $v($k) === ''));
    if ($missing !== []) {
        die_('set ' . implode(', ', array_map(static fn (string $k): string => "NIXI_OTE_{$label}_$k", $missing)) . " (account $label)");
    }
    return ['label' => $label, 'id' => $v('CLIENT_ID'), 'password' => $v('PASSWORD'), 'cert' => $v('CERT'), 'key' => $v('KEY'), 'passphrase' => $v('PASSPHRASE') !== '' ? $v('PASSPHRASE') : null];
}

/** RFC 3492 Punycode for one label, so the IDN scenario also runs where ext-intl is missing. */
function punycode(string $label): string
{
    $cps = [];
    foreach (preg_split('//u', $label, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
        $b = array_map('ord', str_split($ch));
        $cps[] = match (count($b)) {
            1 => $b[0],
            2 => (($b[0] & 0x1F) << 6) | ($b[1] & 0x3F),
            3 => (($b[0] & 0x0F) << 12) | (($b[1] & 0x3F) << 6) | ($b[2] & 0x3F),
            default => (($b[0] & 0x07) << 18) | (($b[1] & 0x3F) << 12) | (($b[2] & 0x3F) << 6) | ($b[3] & 0x3F),
        };
    }
    $digit = static fn (int $d): string => chr($d < 26 ? 97 + $d : 22 + $d);
    $adapt = static function (int $delta, int $points, bool $first): int {
        $delta = $first ? intdiv($delta, 700) : intdiv($delta, 2);
        $delta += intdiv($delta, $points);
        $k = 0;
        while ($delta > 455) {
            $delta = intdiv($delta, 35);
            $k += 36;
        }
        return $k + intdiv(36 * $delta, $delta + 38);
    };
    $out = '';
    foreach ($cps as $c) {
        if ($c < 128) {
            $out .= chr($c);
        }
    }
    $b = $h = strlen($out);
    if ($b > 0) {
        $out .= '-';
    }
    $n = 128;
    $delta = 0;
    $bias = 72;
    while ($h < count($cps)) {
        $m = min(array_filter($cps, static fn (int $c): bool => $c >= $n));
        $delta += ($m - $n) * ($h + 1);
        $n = $m;
        foreach ($cps as $c) {
            if ($c < $n) {
                $delta++;
            }
            if ($c === $n) {
                $q = $delta;
                for ($k = 36; ; $k += 36) {
                    $t = $k <= $bias ? 1 : ($k >= $bias + 26 ? 26 : $k - $bias);
                    if ($q < $t) {
                        break;
                    }
                    $out .= $digit($t + ($q - $t) % (36 - $t));
                    $q = intdiv($q - $t, 36 - $t);
                }
                $out .= $digit($q);
                $bias = $adapt($delta, $h + 1, $h === $b);
                $delta = 0;
                $h++;
            }
        }
        $delta++;
        $n++;
    }
    return 'xn--' . $out;
}

/** A client of one account that counts its open session, so the suite never holds more than four. */
final class Slot
{
    public static int $open = 0;
    private ?NixiEppClient $client = null;
    private bool $counted = false;

    /** @param array<string, mixed> $options */
    public function __construct(private readonly array $options)
    {
    }

    public function client(): NixiEppClient
    {
        return $this->client ??= new NixiEppClient($this->options);
    }

    public function connect(): Greeting
    {
        $c = $this->client();
        if (!$c->isConnected() && !$this->counted) {
            if (self::$open >= MAX_OPEN) {
                throw new \LogicException('the suite never opens more than ' . MAX_OPEN . ' sessions at once');
            }
            self::$open++;
            $this->counted = true;
        }
        try {
            return $c->connect();
        } catch (\Throwable $e) {
            $this->uncount();
            throw $e;
        }
    }

    public function close(): void
    {
        $this->client?->close();
        $this->uncount();
    }

    /** The client with an open session: a session the registry ended (idle) is opened again. */
    public function live(): NixiEppClient
    {
        if (!$this->client()->isConnected()) {
            $this->close();
            $this->connect();
        }
        return $this->client();
    }

    public function connected(): bool
    {
        return $this->client !== null && $this->client->isConnected();
    }

    private function uncount(): void
    {
        if ($this->counted) {
            self::$open--;
        }
        $this->counted = false;
    }
}

final class Suite
{
    private string $host;
    private int $port;
    private bool $defaultEndpoint;
    private bool $local;
    private ?string $ca;
    /** @var array{label: string, id: string, password: string, cert: string, key: string, passphrase: ?string} */
    private array $a;
    /** @var array{label: string, id: string, password: string, cert: string, key: string, passphrase: ?string} */
    private array $b;
    private string $prefix;
    /** @var list<string> */
    private array $only;
    private bool $allowPasswordChange;
    private int $idleSeconds;
    private int $transferWait;
    private string $idnTable;
    private int $readTimeout;
    /** @var list<string> glue addresses for S05, from NIXI_OTE_GLUE_IPV4 and NIXI_OTE_GLUE_IPV6 */
    private array $glue;
    private string $stamp;
    private string $out;
    private string $transcript;
    private Slot $ca_;
    private Slot $cb;
    /** @var list<array<string, mixed>> */
    private array $steps = [];
    /** @var array<string, mixed> */
    private array $report;
    private int $n = 0;
    /** @var list<string> */
    private array $nsExt;
    /** @var array<string, mixed> */
    private array $contact = ['name' => 'OTE Test Person', 'org' => 'OTE Test Org', 'street' => ['1 Test Road'], 'city' => 'New Delhi', 'sp' => 'Delhi', 'pc' => '110001', 'cc' => 'IN', 'voice' => '+91.1100000000', 'email' => 'ote-test@example.com'];
    /** @var array<string, mixed> */
    private array $ctx = [];

    public function __construct()
    {
        $this->host = strtolower((string) (getenv('NIXI_OTE_HOST') ?: OTE_HOST));
        $this->port = (int) (getenv('NIXI_OTE_PORT') ?: 700);
        $local = $this->local = in_array($this->host, ['localhost', '127.0.0.1', '::1'], true);
        $labels = explode('.', $this->host);
        $oteLabel = array_filter($labels, static fn (string $l): bool => $l === 'ote' || str_starts_with($l, 'ote-') || str_ends_with($l, '-ote')) !== [];
        // Refuse anything that could be production: only the OT&E host, a host with an "ote" label,
        // or a local test registry.
        if ($this->host === PRODUCTION_HOST || (!$local && !$oteLabel)) {
            die_("refusing to run against {$this->host}: this suite runs only against OT&E (default " . OTE_HOST . ')');
        }
        $this->defaultEndpoint = $this->host === OTE_HOST && $this->port === 700;
        $ca = (string) getenv('NIXI_OTE_CA');
        $this->ca = $ca !== '' ? $ca : null;
        if (!$this->defaultEndpoint && $this->ca === null) {
            die_('NIXI_OTE_CA is required when NIXI_OTE_HOST or NIXI_OTE_PORT is not the OT&E default');
        }
        $this->a = account('A');
        $this->b = account('B');
        $this->prefix = strtoupper((string) (getenv('NIXI_OTE_PREFIX') ?: 'OTE'));
        $this->only = array_values(array_filter(array_map(static fn (string $s): string => strtoupper(trim($s)), explode(',', (string) getenv('NIXI_OTE_ONLY')))));
        $this->allowPasswordChange = getenv('NIXI_OTE_ALLOW_PASSWORD_CHANGE') === '1';
        $this->idleSeconds = (int) (getenv('NIXI_OTE_IDLE_SECONDS') ?: 45);
        $this->transferWait = (int) (getenv('NIXI_OTE_TRANSFER_WAIT') ?: 0);
        $this->idnTable = (string) (getenv('NIXI_OTE_IDN_TABLE') ?: 'hi');
        $this->readTimeout = (int) (getenv('NIXI_OTE_READ_TIMEOUT') ?: 60);
        // The registry refuses documentation addresses as glue (OT&E: 2306), so S05 needs real
        // public addresses of a name server you control; it is skipped without them.
        $this->glue = array_values(array_filter([(string) getenv('NIXI_OTE_GLUE_IPV4'), (string) getenv('NIXI_OTE_GLUE_IPV6')], static fn (string $ip): bool => $ip !== ''));

        $started = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->stamp = $started->format('YmdHis');
        $out = (string) getenv('NIXI_OTE_OUT');
        // Never inside the repository: the report names the accounts and the domains of the run.
        $this->out = $out !== '' ? $out : rtrim(sys_get_temp_dir(), '/') . "/nixi-epp-ote-{$this->stamp}";
        if (!is_dir($this->out) && !mkdir($this->out, 0700, true)) {
            die_("cannot create the report folder {$this->out}");
        }
        $this->transcript = $this->out . '/transcript.log';
        file_put_contents($this->transcript, '');
        $this->nsExt = ["ns1.ote-{$this->stamp}.example.com", "ns2.ote-{$this->stamp}.example.com"];
        $this->report = [
            'suite' => 'nixi-epp OT&E live suite (PHP)',
            'started' => $started->format('Y-m-d\TH:i:s.v\Z'),
            'php' => PHP_VERSION,
            'host' => $this->host,
            'port' => $this->port,
            'accounts' => ['A' => $this->a['id'], 'B' => $this->b['id']],
            'greeting' => null,
            'steps' => [],
            'created' => ['A' => ['domains' => [], 'hosts' => [], 'contacts' => []], 'B' => ['domains' => [], 'hosts' => [], 'contacts' => []]],
            'leftovers' => [],
        ];
        try {
            $this->ca_ = $this->slot($this->a);
            $this->cb = $this->slot($this->b);
        } catch (NixiEppException $e) {
            die_('the configuration is refused: ' . $e->getMessage());
        }
    }

    /**
     * @param array{label: string, id: string, password: string, cert: string, key: string, passphrase: ?string} $acc
     * @return array<string, mixed>
     */
    private function options(array $acc): array
    {
        $transcript = $this->transcript;
        $label = $acc['label'];
        $o = [
            'environment' => 'ote',
            'clientId' => $acc['id'],
            'password' => $acc['password'],
            'certificate' => $acc['cert'],
            'privateKey' => $acc['key'],
            'clTRIDPrefix' => $this->prefix,
            'contactIdPrefix' => $this->prefix,
            'timeouts' => ['connect' => 15, 'read' => $this->readTimeout],
            // The library masks passwords, auth codes and <authInfo> before an event is built.
            'logger' => static function (array $e) use ($transcript, $label): void {
                $line = json_encode(['t' => gmdate('Y-m-d\TH:i:s\Z'), 'account' => $label] + $e, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                file_put_contents($transcript, $line . "\n", FILE_APPEND);
            },
        ];
        if ($acc['passphrase'] !== null) {
            $o['passphrase'] = $acc['passphrase'];
        }
        if (!$this->defaultEndpoint) {
            $o += ['host' => $this->host, 'port' => $this->port, 'caFile' => $this->ca];
            // A local test registry takes documentation addresses as glue (test-only option).
            if ($this->local) {
                $o['allowDocumentationAddresses'] = true;
            }
        } elseif ($this->ca !== null) {
            $o['caFile'] = $this->ca;
        }
        return $o;
    }

    /** @param array{label: string, id: string, password: string, cert: string, key: string, passphrase: ?string} $acc */
    private function slot(array $acc): Slot
    {
        $s = new Slot($this->options($acc));
        $s->client(); // the options are checked here, before any connection
        return $s;
    }

    // ─── steps and the report ────────────────────────────────────────────────

    /** @param array<string, mixed> $e */
    private static function describe(array $e): string
    {
        return match (true) {
            !empty($e['ok']) => 'success (code < 2000)',
            isset($e['codes']) => 'code ' . implode(' or ', $e['codes']),
            isset($e['refused']) => 'refused (' . implode(' or ', $e['refused']) . ')',
            isset($e['kind']) => 'error kind ' . $e['kind'],
            !empty($e['record']) => 'recorded only',
            default => 'custom check',
        };
    }

    /**
     * Runs one step. $expect: ['ok' => true] | ['codes' => [...]] | ['refused' => [...]] | ['kind' => k]
     * | ['record' => true], plus an optional 'check' => fn ($result): true|string.
     *
     * @param array<string, mixed> $expect
     * @return array{res: mixed, err: ?\Throwable}
     */
    private function step(string $id, string $command, array $expect, callable $fn): array
    {
        $t0 = hrtime(true);
        $res = null;
        $err = null;
        try {
            $res = $fn();
        } catch (\Throwable $e) {
            $err = $e;
        }
        $ms = (int) round((hrtime(true) - $t0) / 1e6);
        $epp = $err instanceof NixiEppException ? $err : null;
        $code = $res instanceof Result ? $res->code : ($epp?->eppCode);
        $entry = [
            'id' => $id,
            'command' => $command,
            'expected' => self::describe($expect),
            'code' => $code,
            'msg' => $res instanceof Result ? $res->message : ($err !== null ? $err->getMessage() : null),
            'reason' => $epp !== null && $epp->reasons !== [] ? implode('; ', $epp->reasons) : null,
            'kind' => $epp?->kind ?? ($err !== null ? 'exception' : null),
            'ms' => $ms,
            'pass' => null,
            'note' => null,
        ];
        if (empty($expect['record'])) {
            if (!empty($expect['ok'])) {
                $ok = $err === null;
            } elseif (isset($expect['codes'])) {
                $ok = $code !== null && in_array($code, $expect['codes'], true);
            } elseif (isset($expect['refused'])) {
                $ok = $err !== null && $code !== null && in_array($code, $expect['refused'], true);
            } elseif (isset($expect['kind'])) {
                $ok = $epp !== null && $epp->kind === $expect['kind'];
            } else {
                $ok = $err === null;
            }
            if ($ok && isset($expect['check']) && $err === null) {
                $c = ($expect['check'])($res);
                if ($c !== true) {
                    $ok = false;
                    $entry['note'] = (string) $c;
                }
            }
            $entry['pass'] = $ok;
        }
        $this->steps[] = $entry;
        $mark = $entry['pass'] === null ? 'NOTE' : ($entry['pass'] ? 'PASS' : 'FAIL');
        printf("%s  %-8s %-26s %s  %s (%d ms)\n", $mark, $id, $command, $entry['code'] ?? '-', substr((string) ($entry['note'] ?? $entry['msg'] ?? ''), 0, 140), $ms);
        return ['res' => $res, 'err' => $err];
    }

    private function note(string $id, string $text): void
    {
        $this->steps[] = ['id' => $id, 'command' => 'note', 'expected' => 'recorded only', 'code' => null, 'msg' => $text, 'reason' => null, 'kind' => null, 'ms' => 0, 'pass' => null, 'note' => null];
        printf("NOTE  %-8s %s\n", $id, $text);
    }

    // ─── shared objects (created on demand, so NIXI_OTE_ONLY works) ──────────

    private function name(string $zone = 'in'): string
    {
        return "ote-{$this->stamp}-" . (++$this->n) . ".$zone";
    }

    private function a(): NixiEppClient
    {
        return $this->ca_->live();
    }

    private function b(): NixiEppClient
    {
        return $this->cb->live();
    }

    private function needContacts(): void
    {
        if (isset($this->ctx['registrant'])) {
            return;
        }
        foreach (['registrant', 'tech'] as $role) {
            $r = $this->step('setup', 'contact:create', ['ok' => true], fn () => $this->a()->contact->create($this->contact));
            if ($r['res'] !== null) {
                $this->ctx[$role] = $r['res']->id;
                $this->report['created']['A']['contacts'][] = $r['res']->id;
            }
        }
    }

    private function needHostsExt(): void
    {
        if (isset($this->ctx['hostsExt'])) {
            return;
        }
        $r = $this->step('setup', 'host:ensure', ['ok' => true], fn () => $this->a()->host->ensure($this->nsExt));
        if ($r['res'] !== null) {
            array_push($this->report['created']['A']['hosts'], ...$r['res']->created);
        }
        $this->ctx['hostsExt'] = true;
    }

    /** @param array<string, mixed> $extra */
    private function createDomain(string $id, string $zone = 'in', array $extra = []): ?string
    {
        $this->needContacts();
        $d = $this->name($zone);
        $tech = $this->ctx['tech'] ?? null;
        $r = $this->step($id, 'domain:create', ['ok' => true], fn () => $this->a()->domain->create(['name' => $d, 'years' => 1, 'registrant' => $this->ctx['registrant'] ?? '', 'contacts' => ['admin' => $tech, 'tech' => $tech, 'billing' => $tech]] + $extra));
        if ($r['res'] !== null) {
            $this->report['created']['A']['domains'][] = $d;
            return $d;
        }
        return null;
    }

    private function needD1(): ?string
    {
        if (array_key_exists('d1', $this->ctx)) {
            return $this->ctx['d1'];
        }
        $this->needHostsExt();
        $this->ctx['d1'] = $this->createDomain('setup', 'in', ['nameservers' => $this->nsExt]);
        return $this->ctx['d1'];
    }

    private static function year(?string $iso): int
    {
        return (int) substr((string) $iso, 0, 4);
    }

    /** @param list<string> $list */
    private static function join(array $list): string
    {
        return $list === [] ? '-' : implode(' ', $list);
    }

    // ─── scenarios ───────────────────────────────────────────────────────────

    private function s01(): void
    {
        $g = $this->step('S01.1', 'connect A', ['ok' => true], fn () => $this->ca_->connect());
        if ($g['res'] !== null) {
            $this->report['greeting'] = $g['res'];
        }
        $this->step('S01.2', 'connect B', ['ok' => true], fn () => $this->cb->connect());
        $this->step('S01.3', 'hello A', ['ok' => true], fn () => $this->ca_->client()->hello());
        $this->step('S01.4', 'hello B', ['ok' => true], fn () => $this->cb->client()->hello());
        $this->step('S01.5', 'logout A', ['ok' => true], fn () => $this->ca_->close());
        $this->step('S01.6', 'logout B', ['ok' => true], fn () => $this->cb->close());
        $this->note('S01.7', 'greeting: ' . json_encode($this->report['greeting'], JSON_UNESCAPED_SLASHES));
    }

    private function s02(): void
    {
        $this->needContacts();
        $reg = $this->ctx['registrant'] ?? 'NONE';
        $free = $this->prefix . '_FREE' . substr($this->stamp, -6);
        $this->step('S02.1', 'contact:check', ['ok' => true, 'check' => fn ($r) => ($r->contacts[0]->available === false && $r->contacts[1]->available === true) ?: 'registrant should be taken, the other free'], fn () => $this->a()->contact->check([$reg, $free]));
        $this->step('S02.2', 'contact:info', ['ok' => true, 'check' => fn ($r) => $r->name === $this->contact['name'] ?: "name is {$r->name}"], fn () => $this->a()->contact->info($reg));
        $this->step('S02.3', 'contact:update', ['ok' => true], fn () => $this->a()->contact->update($reg, ['chg' => ['street' => ['2 Test Road'], 'city' => 'Mumbai', 'sp' => 'Maharashtra', 'pc' => '400001', 'cc' => 'IN', 'voice' => '+91.2200000000']]));
        $this->step('S02.4', 'contact:info', ['ok' => true, 'check' => fn ($r) => ($r->city === 'Mumbai' && $r->voice === '+91.2200000000') ?: "city {$r->city}, voice {$r->voice}"], fn () => $this->a()->contact->info($reg));
        $spare = $this->step('S02.5', 'contact:create', ['ok' => true], fn () => $this->a()->contact->create($this->contact));
        if ($spare['res'] !== null) {
            $id = $spare['res']->id;
            $del = $this->step('S02.6', 'contact:delete (unused)', ['ok' => true], fn () => $this->a()->contact->delete($id));
            if ($del['err'] !== null) {
                $this->report['created']['A']['contacts'][] = $id;
            }
        }
    }

    private function s04(): void
    {
        $this->needHostsExt();
        $this->needContacts();
        $d1 = $this->ctx['d1'] = $this->createDomain('S04.1', 'in', ['nameservers' => $this->nsExt]);
        if ($d1 === null) {
            return;
        }
        $info = $this->step('S04.2', 'domain:info', ['ok' => true, 'check' => fn ($r) => $r->sponsored ?: "clID {$r->clID}"], fn () => $this->a()->domain->info($d1));
        if ($info['res'] !== null) {
            $this->ctx['d1auth'] = $info['res']->authInfo;
            $this->note('S04.3', "exDate {$info['res']->exDate}, statuses " . self::join($info['res']->statuses) . ', rgp ' . self::join($info['res']->rgpStatuses));
        }
        $auth = $this->ctx['d1auth'] ?? null;
        if (is_string($auth)) {
            $this->step('S04.4', 'domain:info with authInfo', ['ok' => true, 'check' => fn ($r) => $r->authInfo === $auth ?: 'authInfo differs'], fn () => $this->a()->domain->info($d1, ['authInfo' => $auth]));
        }
        // What another registrar sees: no auth code without it, a refusal with a wrong one, the
        // domain and its auth code with the right one.
        $aid = $this->a['id'];
        $this->step('S04.8', 'B domain:info (no authInfo)', ['ok' => true, 'check' => fn ($r) => (strcasecmp((string) $r->clID, $aid) === 0 && $r->authInfo === null && !$r->sponsored) ?: "clID {$r->clID}, authInfo " . ($r->authInfo === null ? 'absent' : 'RETURNED')], fn () => $this->b()->domain->info($d1));
        $this->step('S04.9', 'B domain:info (wrong authInfo)', ['refused' => [2202, 2201]], fn () => $this->b()->domain->info($d1, ['authInfo' => 'Wrong-Code-1']));
        if (is_string($auth)) {
            $this->step('S04.10', 'B domain:info (right authInfo)', ['ok' => true, 'check' => fn ($r) => (strcasecmp((string) $r->clID, $aid) === 0 && $r->authInfo === $auth) ?: "clID {$r->clID}, authInfo " . ($r->authInfo === null ? 'absent' : 'differs')], fn () => $this->b()->domain->info($d1, ['authInfo' => $auth]));
        }
        $nons = $this->createDomain('S04.5', 'co.in');
        if ($nons !== null) {
            $i = $this->step('S04.6', 'domain:info (no NS)', ['ok' => true], fn () => $this->a()->domain->info($nons));
            if ($i['res'] !== null) {
                $this->note('S04.7', 'a new .co.in domain without NS: statuses ' . self::join($i['res']->statuses) . ', rgp ' . self::join($i['res']->rgpStatuses));
            }
        }
    }

    private function s03(): void
    {
        $d1 = $this->needD1();
        if ($d1 === null) {
            return;
        }
        $free = "ote-{$this->stamp}-free.in";
        $this->step('S03.1', 'domain:check', ['ok' => true, 'check' => static function ($r) use ($free, $d1) {
            $by = [];
            foreach ($r->domains as $d) {
                $by[$d->name] = $d->available;
            }
            return (($by[$free] ?? null) === true && ($by[$d1] ?? null) === false) ?: 'got ' . json_encode($by);
        }], fn () => $this->a()->domain->check([$free, $d1]));
        $this->step('S03.2', 'domain:check invalid name', ['kind' => NixiEppException::VALIDATION], fn () => $this->a()->domain->check(['bad_name!.in']));
    }

    private function s05(): void
    {
        $d1 = $this->needD1();
        if ($d1 === null) {
            return;
        }
        if ($this->glue === []) {
            $this->note('S05', 'skipped: set NIXI_OTE_GLUE_IPV4 (and NIXI_OTE_GLUE_IPV6) to public addresses of a name server you control; the registry refuses documentation addresses (2306) and a host inside .in without glue (2308)');
            return;
        }
        $glue = $this->glue;
        $h = "ns1.$d1";
        $label = count($glue) === 2 ? 'v4+v6' : (str_contains($glue[0], ':') ? 'v6' : 'v4');
        $made = $this->step('S05.1', "host:create (in-zone, $label)", ['ok' => true], fn () => $this->a()->host->create($h, $glue));
        if ($made['res'] !== null) {
            $this->report['created']['A']['hosts'][] = $h;
        }
        $same = static fn (array $want, array $got): bool => array_diff($want, $got) === [] && array_diff($got, $want) === [];
        $this->step('S05.2', 'host:info', ['ok' => true, 'check' => fn ($r) => $same(array_map([Validate::class, 'canonicalIp'], $glue), $r->addrs) ?: 'addrs ' . implode(',', $r->addrs)], fn () => $this->a()->host->info($h));
        if (count($glue) === 2) {
            $first = [Validate::canonicalIp($glue[0])];
            $this->step('S05.3', 'host:update addrs', ['ok' => true], fn () => $this->a()->host->setAddresses($h, $first));
            $this->step('S05.4', 'host:info', ['ok' => true, 'check' => fn ($r) => $same($first, $r->addrs) ?: 'addrs ' . implode(',', $r->addrs)], fn () => $this->a()->host->info($h));
        } else {
            $this->note('S05.3', 'address change skipped: it needs both NIXI_OTE_GLUE_IPV4 and NIXI_OTE_GLUE_IPV6');
        }
        $this->step('S05.5', 'domain:update NS (child host)', ['ok' => true], fn () => $this->a()->domain->setNameservers($d1, [$h, $this->nsExt[0]]));
        $this->step('S05.6', 'domain:info', ['ok' => true, 'check' => fn ($r) => in_array($h, $r->nameservers, true) ?: 'NS ' . implode(',', $r->nameservers)], fn () => $this->a()->domain->info($d1));
    }

    private function s06(): void
    {
        $d1 = $this->needD1();
        if ($d1 === null) {
            return;
        }
        $ns = $this->nsExt;
        $this->step('S06.1', 'domain:update NS exact set', ['ok' => true], fn () => $this->a()->domain->setNameservers($d1, $ns));
        $this->step('S06.2', 'domain:info', ['ok' => true, 'check' => fn ($r) => (count($r->nameservers) === 2 && array_diff($ns, $r->nameservers) === []) ?: 'NS ' . implode(',', $r->nameservers)], fn () => $this->a()->domain->info($d1));
        $this->step('S06.3', 'domain:update lock on', ['ok' => true], fn () => $this->a()->domain->setLock($d1, true));
        $this->step('S06.4', 'domain:info', ['ok' => true, 'check' => fn ($r) => in_array('clientTransferProhibited', $r->statuses, true) ?: 'statuses ' . implode(' ', $r->statuses)], fn () => $this->a()->domain->info($d1));
        $this->step('S06.5', 'domain:update lock off', ['ok' => true], fn () => $this->a()->domain->setLock($d1, false));
        $this->step('S06.6', 'domain:info', ['ok' => true, 'check' => fn ($r) => !in_array('clientTransferProhibited', $r->statuses, true) ?: 'statuses ' . implode(' ', $r->statuses)], fn () => $this->a()->domain->info($d1));
        $other = $this->step('S06.7', 'contact:create', ['ok' => true], fn () => $this->a()->contact->create($this->contact));
        if ($other['res'] !== null) {
            $id = $other['res']->id;
            $this->report['created']['A']['contacts'][] = $id;
            $this->step('S06.8', 'domain:update tech contact', ['ok' => true], fn () => $this->a()->domain->setContacts($d1, ['tech' => $id]));
            $this->step('S06.9', 'domain:info', ['ok' => true, 'check' => fn ($r) => ($r->contacts['tech'] ?? null) === $id ?: 'tech ' . ($r->contacts['tech'] ?? '-')], fn () => $this->a()->domain->info($d1));
        }
        $code = NixiEppClient::generateAuthCode();
        $this->step('S06.10', 'domain:update authInfo', ['ok' => true], fn () => $this->a()->domain->resetAuthCode($d1, $code));
        $this->step('S06.11', 'domain:info', ['ok' => true, 'check' => fn ($r) => $r->authInfo === $code ?: 'authInfo not the new code'], fn () => $this->a()->domain->info($d1));
    }

    private function s07(): void
    {
        $d1 = $this->needD1();
        if ($d1 === null) {
            return;
        }
        $before = $this->step('S07.1', 'domain:info', ['ok' => true], fn () => $this->a()->domain->info($d1))['res'];
        if ($before === null) {
            return;
        }
        $old = (string) $before->exDate;
        $r1 = $this->step('S07.2', 'domain:renew 1y (correct)', ['ok' => true, 'check' => fn ($r) => self::year($r->exDate) === self::year($old) + 1 ?: "exDate {$r->exDate}"], fn () => $this->a()->domain->renew($d1, $old, 1));
        $this->step('S07.3', 'domain:renew 1y (OLD curExpDate)', ['refused' => [2004, 2005, 2306]], fn () => $this->a()->domain->renew($d1, $old, 1));
        if ($r1['res'] !== null) {
            $cur = (string) $r1['res']->exDate;
            $this->step('S07.4', 'domain:renew 2y', ['ok' => true, 'check' => fn ($r) => self::year($r->exDate) === self::year($old) + 3 ?: "exDate {$r->exDate}"], fn () => $this->a()->domain->renew($d1, $cur, 2));
        }
        $after = $this->step('S07.5', 'domain:info', ['ok' => true], fn () => $this->a()->domain->info($d1));
        if ($after['res'] !== null) {
            $this->note('S07.6', "after renews: exDate {$after['res']->exDate}, rgp " . self::join($after['res']->rgpStatuses));
        }
    }

    private function s08(): void
    {
        $dT = $this->createDomain('S08.1');
        if ($dT === null) {
            return;
        }
        $code = NixiEppClient::generateAuthCode();
        $this->step('S08.2', 'domain:update authInfo', ['ok' => true], fn () => $this->a()->domain->resetAuthCode($dT, $code));
        $this->step('S08.3', 'domain:update unlock', ['ok' => true], fn () => $this->a()->domain->setLock($dT, false));
        $this->step('S08.4', 'B transfer request (wrong code)', ['refused' => [2202, 2201]], fn () => $this->b()->domain->transferRequest($dT, ['authInfo' => 'Wrong-Code-1']));
        $this->step('S08.5', 'B transfer request', ['codes' => [1001, 1000], 'check' => fn ($r) => $r->trStatus === 'pending' ?: "trStatus {$r->trStatus}"], fn () => $this->b()->domain->transferRequest($dT, ['authInfo' => $code]));
        $this->step('S08.6', 'A transfer query', ['ok' => true, 'check' => fn ($r) => $r->trStatus === 'pending' ?: "trStatus {$r->trStatus}"], fn () => $this->a()->domain->transferQuery($dT));
        $this->step('S08.7', 'A transfer reject', ['ok' => true, 'check' => fn ($r) => $r->trStatus === 'clientRejected' ?: "trStatus {$r->trStatus}"], fn () => $this->a()->domain->transferReject($dT));
        $this->step('S08.8', 'B transfer request again', ['codes' => [1001, 1000]], fn () => $this->b()->domain->transferRequest($dT, ['authInfo' => $code]));
        $approve = $this->step('S08.9', 'A transfer approve', ['record' => true], fn () => $this->a()->domain->transferApprove($dT));
        $moved = $approve['err'] === null && $approve['res']?->trStatus === 'clientApproved';
        if (!$moved) {
            $why = $approve['err'] !== null ? $approve['err']->getMessage() : (string) $approve['res']?->trStatus;
            $this->note('S08.10', "approval not done by the losing registrar ($why); waiting up to {$this->transferWait} s for the registry to approve");
            $end = time() + $this->transferWait;
            while (!$moved && time() < $end) {
                sleep(30);
                $q = $this->step('S08.11', 'B transfer query', ['record' => true], fn () => $this->b()->domain->transferQuery($dT));
                $moved = in_array($q['res']?->trStatus, ['serverApproved', 'clientApproved'], true);
            }
        } else {
            $this->note('S08.10', 'approved by the losing registrar (clientApproved)');
        }
        if ($moved) {
            $this->report['created']['A']['domains'] = array_values(array_diff($this->report['created']['A']['domains'], [$dT]));
            $this->report['created']['B']['domains'][] = $dT;
            $bid = $this->b['id'];
            $this->step('S08.12', 'B domain:info', ['ok' => true, 'check' => fn ($r) => strcasecmp((string) $r->clID, $bid) === 0 ?: "clID {$r->clID}"], fn () => $this->b()->domain->info($dT));
            $this->step('S08.13', 'A domain:info (transferred away)', ['record' => true], fn () => $this->a()->domain->info($dT));
        } else {
            $this->note('S08.12', 'transfer not completed: B info and A transferred-away info skipped');
        }
        $dT2 = $this->createDomain('S08.14', 'co.in');
        if ($dT2 !== null) {
            $code2 = NixiEppClient::generateAuthCode();
            $this->step('S08.15', 'domain:update authInfo', ['ok' => true], fn () => $this->a()->domain->resetAuthCode($dT2, $code2));
            $this->step('S08.16', 'B transfer request', ['codes' => [1001, 1000]], fn () => $this->b()->domain->transferRequest($dT2, ['authInfo' => $code2]));
            $this->step('S08.17', 'B transfer cancel', ['ok' => true, 'check' => fn ($r) => $r->trStatus === 'clientCancelled' ?: "trStatus {$r->trStatus}"], fn () => $this->b()->domain->transferCancel($dT2));
        }
    }

    private function s09(): void
    {
        foreach (['A' => fn () => $this->a(), 'B' => fn () => $this->b()] as $label => $c) {
            for ($i = 0; $i < 50; $i++) {
                $m = $this->step("S09.$label", "poll request $label", ['ok' => true], fn () => $c()->poll->request());
                $msg = $m['res'];
                if ($msg === null || $msg->count === 0 || $msg->id === null) {
                    break;
                }
                $t = $msg->transfer !== null ? " (transfer {$msg->transfer->name} {$msg->transfer->trStatus})" : '';
                $this->note("S09.$label", "message {$msg->id}: {$msg->text}$t");
                $id = $msg->id;
                $this->step("S09.$label", "poll ack $label", ['ok' => true], fn () => $c()->poll->ack($id));
            }
        }
    }

    private function s10(): void
    {
        $fresh = $this->createDomain('S10.1');
        if ($fresh !== null) {
            $this->step('S10.2', 'domain:delete (add grace)', ['codes' => [1000, 1001]], fn () => $this->a()->domain->delete($fresh));
            $gone = $this->step('S10.3', 'domain:info after delete', ['record' => true], fn () => $this->a()->domain->info($fresh));
            $purged = $gone['err'] instanceof NixiEppException && $gone['err']->eppCode === 2303;
            $this->note('S10.4', $purged ? 'deleted inside add grace: purged at once (2303)' : 'still there after delete: rgp ' . self::join($gone['res']->rgpStatuses ?? []) . ', statuses ' . self::join($gone['res']->statuses ?? []));
            if ($purged) {
                $this->report['created']['A']['domains'] = array_values(array_diff($this->report['created']['A']['domains'], [$fresh]));
            }
        }
        $older = $this->createDomain('S10.5');
        if ($older === null) {
            return;
        }
        $i = $this->step('S10.6', 'domain:info', ['ok' => true], fn () => $this->a()->domain->info($older));
        if ($i['res'] !== null) {
            $ex = (string) $i['res']->exDate;
            $this->step('S10.7', 'domain:renew (leaves add grace)', ['ok' => true], fn () => $this->a()->domain->renew($older, $ex, 1));
        }
        $this->step('S10.8', 'domain:delete (renew grace)', ['codes' => [1001, 1000]], fn () => $this->a()->domain->delete($older));
        $after = $this->step('S10.9', 'domain:info after delete', ['record' => true], fn () => $this->a()->domain->info($older));
        if ($after['err'] instanceof NixiEppException && $after['err']->eppCode === 2303) {
            $this->report['created']['A']['domains'] = array_values(array_diff($this->report['created']['A']['domains'], [$older]));
        }
        if ($after['res'] !== null) {
            $this->note('S10.10', 'after delete: statuses ' . self::join($after['res']->statuses) . ', rgp ' . self::join($after['res']->rgpStatuses));
        }
        if (!($this->a()->greeting()?->offers(NixiEppClient::EXT_RGP) ?? false)) {
            $this->note('S10.11', 'rgp-1.0 not offered: restore skipped');
            return;
        }
        $restored = $this->step('S10.11', 'domain:restore (rgp request)', ['record' => true], fn () => $this->a()->domain->restore($older));
        $st = $this->step('S10.12', 'domain:info after restore', ['record' => true], fn () => $this->a()->domain->info($older));
        $pendingRestore = $st['res'] !== null && in_array('pendingRestore', $st['res']->rgpStatuses, true);
        $answer = $restored['res']?->code ?? ($restored['err'] instanceof NixiEppException ? $restored['err']->eppCode : null);
        $this->note('S10.13', 'restore answer ' . ($answer ?? '-') . '; rgp after: ' . self::join($st['res']->rgpStatuses ?? []) . '; report ' . ($pendingRestore ? 'NEEDED' : 'not needed'));
        if ($pendingRestore) {
            $reg = (string) ($this->ctx['registrant'] ?? '');
            $this->step('S10.14', 'domain:restore report', ['record' => true], fn () => $this->a()->domain->restoreReport($older, [
                'preData' => "Registrant $reg",
                'postData' => "Registrant $reg",
                'delTime' => gmdate('Y-m-d\TH:i:s\Z', time() - 60),
                'resTime' => gmdate('Y-m-d\TH:i:s\Z'),
                'resReason' => 'OT&E test of the restore report.',
                'statements' => ['This registrar has not restored the domain name in order to assume the rights to use or sell it.', 'The information in this report is true to the best of our knowledge.'],
            ]));
            $fin = $this->step('S10.15', 'domain:info after report', ['record' => true], fn () => $this->a()->domain->info($older));
            if ($fin['res'] !== null) {
                $this->note('S10.16', 'after the report: statuses ' . self::join($fin['res']->statuses) . ', rgp ' . self::join($fin['res']->rgpStatuses));
            }
        }
    }

    private function s11(): void
    {
        if (!($this->a()->greeting()?->offers(NixiEppClient::EXT_FEE) ?? false)) {
            $this->note('S11', 'fee-0.7 not offered by the greeting');
            return;
        }
        $d1 = $this->needD1();
        if ($d1 === null) {
            return;
        }
        foreach ([[1, 'create', "ote-{$this->stamp}-fee.in"], [2, 'renew', $d1], [3, 'transfer', $d1], [4, 'restore', $d1]] as [$i, $command, $n2]) {
            $r = $this->step("S11.$i", "fee check $command", ['ok' => true], fn () => $this->a()->domain->check([$n2], ['fee' => ['command' => $command, 'years' => 1]]));
            if ($r['res'] !== null) {
                $f = $r['res']->domains[0]->fee ?? null;
                $this->note("S11.$i", $f !== null ? "$command: {$f->total} {$f->currency}" . ($f->class !== null ? " ({$f->class})" : '') : "$command: no fee data returned");
            }
        }
    }

    private function s12(): void
    {
        if (!($this->a()->greeting()?->offers(NixiEppClient::EXT_SECDNS) ?? false)) {
            $this->note('S12', 'secDNS-1.1 not offered by the greeting');
            return;
        }
        $d1 = $this->needD1();
        if ($d1 === null) {
            return;
        }
        $ds = ['keyTag' => 12345, 'alg' => 13, 'digestType' => 2, 'digest' => strtoupper(bin2hex(random_bytes(32)))];
        $this->step('S12.1', 'domain:update add dsData', ['ok' => true], fn () => $this->a()->domain->update($d1, ['add' => ['dsData' => [$ds]]]));
        $this->step('S12.2', 'domain:info', ['ok' => true, 'check' => static function ($r) use ($ds) {
            foreach ($r->dsData as $x) {
                if ($x->keyTag === $ds['keyTag'] && $x->digest === $ds['digest']) {
                    return true;
                }
            }
            return 'dsData ' . json_encode($r->dsData);
        }], fn () => $this->a()->domain->info($d1));
        $this->step('S12.3', 'domain:update rem dsData', ['ok' => true], fn () => $this->a()->domain->update($d1, ['rem' => ['dsData' => 'all']]));
        $this->step('S12.4', 'domain:info', ['ok' => true, 'check' => fn ($r) => $r->dsData === [] ?: 'dsData ' . json_encode($r->dsData)], fn () => $this->a()->domain->info($d1));
    }

    private function s13(): void
    {
        if (!($this->a()->greeting()?->offers(NixiEppClient::EXT_IDN) ?? false)) {
            $this->note('S13', 'idn-1.0 not offered by the greeting');
            return;
        }
        // Measured on OT&E: the table "hi" is the registry's hin_deva; it is refused under .in (2004
        // "idn table hin_deva invalid for this tld"); under .भारत it is a table, and a label holding
        // Devanagari digits was refused ("invalid idn ... for table hin_deva"). So the labels here are
        // Devanagari letters only, unique per run: no digits, no ASCII. Each create is recorded, and
        // only the info of a created name is checked. The registry echoes U-labels garbled (UTF-8 read
        // as Latin-1): the checks use the library's uname, never an echoed U-label.
        $this->needContacts();
        $tech = $this->ctx['tech'] ?? null;
        foreach ([[1, 'in', true, 2], [3, 'भारत', true, 5], [4, 'in', false, 6]] as [$n, $tld, $withTable, $infoId]) {
            $label = 'परीक्षा' . $this->letters((string) $n);
            $idn = "$label.$tld";
            // Without ext-intl the library takes only the A-label (xn--...): give it that form then.
            $name = function_exists('idn_to_ascii') ? $idn : punycode($label) . '.' . ($tld === 'in' ? 'in' : 'xn--h2brj9c');
            if ($name !== $idn) {
                $this->note("S13.$n", "ext-intl is not installed: the IDN name is sent as its A-label $name");
            }
            $input = ['name' => $name, 'registrant' => $this->ctx['registrant'] ?? '', 'contacts' => ['admin' => $tech, 'tech' => $tech, 'billing' => $tech]];
            if ($withTable) {
                $input['idnTable'] = $this->idnTable;
            }
            $what = $withTable ? "table {$this->idnTable}" : 'no idn extension';
            $r = $this->step("S13.$n", "domain:create IDN .$tld ($what)", ['record' => true], fn () => $this->a()->domain->create($input));
            if ($r['res'] === null) {
                continue;
            }
            $this->report['created']['A']['domains'][] = $r['res']->name;
            $this->step("S13.$infoId", "domain:info IDN .$tld", ['ok' => true, 'check' => fn ($x) => $x->uname === $idn ?: "uname {$x->uname}"], fn () => $this->a()->domain->info($name));
        }
    }

    /** Six Devanagari consonants from the run's time and an attempt number: a unique label tail without digits. */
    private function letters(string $salt): string
    {
        $consonants = ['क', 'ख', 'ग', 'घ', 'च', 'छ', 'ज', 'झ', 'ट', 'ठ', 'ड', 'ढ', 'त', 'थ', 'द', 'ध', 'न', 'प', 'फ', 'ब'];
        $hash = hash('sha256', $this->stamp . '/' . $salt);
        $out = '';
        for ($i = 0; $i < 6; $i++) {
            $out .= $consonants[hexdec(substr($hash, $i * 2, 2)) % count($consonants)];
        }
        return $out;
    }

    private function s14(): void
    {
        $this->a();
        $extra = [$this->slot($this->a), $this->slot($this->a)];
        $this->step('S14.1', 'connect A (2nd session)', ['ok' => true], fn () => $extra[0]->connect());
        $this->step('S14.2', 'connect A (3rd session)', ['ok' => true], fn () => $extra[1]->connect());
        foreach ($extra as $e) {
            $e->close();
        }
        $idle = $this->slot($this->a);
        $this->step('S14.3', 'connect A (idle test)', ['ok' => true], fn () => $idle->connect());
        $t0 = microtime(true);
        while ($idle->connected() && microtime(true) - $t0 < $this->idleSeconds) {
            usleep(250000);
        }
        $secs = number_format(microtime(true) - $t0, 1);
        $limit = $this->idleSeconds;
        $this->step('S14.4', 'idle session closed by server', ['ok' => true, 'check' => fn () => !$idle->connected() ?: "still open after $limit s"], static fn () => new Result(0, "closed after $secs s", null, null));
        $idle->close();
    }

    private function s16(): void
    {
        $wrong = new Slot($this->options(['password' => 'Wrong-' . substr($this->stamp, -8)] + $this->b));
        $this->step('S16.1', 'login B with a wrong password (once)', ['kind' => NixiEppException::AUTH], fn () => $wrong->connect());
        $wrong->close();
    }

    private function s15(): void
    {
        if (!$this->allowPasswordChange) {
            $this->note('S15', 'skipped: set NIXI_OTE_ALLOW_PASSWORD_CHANGE=1 to run the password change');
            return;
        }
        $original = $this->a['password'];
        $temporary = NixiEppClient::generateAuthCode(16);
        $inForce = 'ORIGINAL';
        $recovery = $this->out . '/password-recovery.txt';
        $id = $this->a['id'];
        $state = static function () use (&$inForce, $recovery, $id): void {
            fwrite(STDERR, "S15 password state for $id: " . match ($inForce) {
                'ORIGINAL' => 'the ORIGINAL password (NIXI_OTE_A_PASSWORD) is in force',
                'TEMPORARY' => "the TEMPORARY password is in force; it is in $recovery (mode 600)",
                default => "UNKNOWN: try the ORIGINAL password first, then the TEMPORARY one in $recovery (mode 600)",
            } . "\n");
        };
        touch($recovery);
        chmod($recovery, 0600);
        file_put_contents($recovery, "$temporary\n");
        $this->ca_->close();
        $unknown = static fn (?\Throwable $e): bool => $e instanceof NixiEppException && in_array($e->kind, [NixiEppException::TIMEOUT, NixiEppException::TRANSPORT, NixiEppException::PROTOCOL], true);

        $c1 = $this->slot($this->a);
        $ch = $this->step('S15.1', 'change password (newPW)', ['ok' => true], static fn () => $c1->client()->changePassword($temporary));
        $c1->close();
        if ($ch['err'] !== null) {
            $inForce = $unknown($ch['err']) ? 'UNKNOWN' : 'ORIGINAL';
            $state();
            return;
        }
        $inForce = 'TEMPORARY';
        $c2 = $this->slot(['password' => $temporary] + $this->a);
        $login = $this->step('S15.2', 'login with the new password', ['ok' => true], static fn () => $c2->connect());
        if ($login['err'] !== null) {
            $c2->close();
            $state();
            return;
        }
        $back = $this->step('S15.3', 'change password back', ['ok' => true], static fn () => $c2->client()->changePassword($original));
        $c2->close();
        if ($back['err'] !== null) {
            $inForce = $unknown($back['err']) ? 'UNKNOWN' : 'TEMPORARY';
            $state();
            return;
        }
        $inForce = 'ORIGINAL';
        $c3 = $this->slot($this->a);
        $this->step('S15.4', 'login with the original password', ['ok' => true], static fn () => $c3->connect());
        $c3->close();
        file_put_contents($recovery, '');
        $state();
    }

    private function cleanup(): void
    {
        foreach (['B' => $this->cb, 'A' => $this->ca_] as $label => $slot) {
            $created = &$this->report['created'][$label];
            try {
                $c = $slot->live();
            } catch (\Throwable $e) {
                $this->report['leftovers'][] = "$label: cannot connect for cleanup ({$e->getMessage()})";
                unset($created);
                continue;
            }
            foreach (array_reverse($created['domains']) as $d) {
                // Name servers off first, so child hosts can be deleted; then the domain.
                $this->step("clean.$label", 'domain:update NS off', ['record' => true], static function () use ($slot, $d) {
                    $info = $slot->live()->domain->info($d);
                    return $info->nameservers !== [] ? $slot->live()->domain->update($d, ['rem' => ['nameservers' => $info->nameservers]]) : $info;
                });
                foreach (array_filter($created['hosts'], static fn (string $x): bool => str_ends_with($x, ".$d")) as $h) {
                    $r = $this->step("clean.$label", 'host:delete', ['record' => true], static fn () => $slot->live()->host->delete($h));
                    if ($r['err'] === null) {
                        $created['hosts'] = array_values(array_diff($created['hosts'], [$h]));
                    }
                }
                $r = $this->step("clean.$label", 'domain:delete', ['record' => true], static fn () => $slot->live()->domain->delete($d));
                if ($r['err'] !== null && !($r['err'] instanceof NixiEppException && $r['err']->eppCode === 2303)) {
                    $this->report['leftovers'][] = "$label domain $d: {$r['err']->getMessage()}";
                }
            }
            foreach ($created['hosts'] as $h) {
                $r = $this->step("clean.$label", 'host:delete', ['record' => true], static fn () => $slot->live()->host->delete($h));
                if ($r['err'] !== null) {
                    $this->report['leftovers'][] = "$label host $h: {$r['err']->getMessage()}";
                }
            }
            foreach ($created['contacts'] as $id) {
                $r = $this->step("clean.$label", 'contact:delete', ['record' => true], static fn () => $slot->live()->contact->delete($id));
                if ($r['err'] !== null) {
                    // Expected (OT&E: 2305): a domain in pendingDelete keeps its contacts until it is purged.
                    $this->report['leftovers'][] = "$label contact $id: {$r['err']->getMessage()} (a contact of a domain in pendingDelete stays until the registry purges it)";
                }
            }
            unset($created);
        }
        $this->ca_->close();
        $this->cb->close();
    }

    // ─── run ─────────────────────────────────────────────────────────────────

    public function run(): int
    {
        $order = ['S01', 'S02', 'S04', 'S03', 'S05', 'S06', 'S07', 'S11', 'S12', 'S13', 'S08', 'S09', 'S10', 'S14', 'S16'];
        echo "OT&E suite against {$this->host}:{$this->port} as A={$this->a['id']}, B={$this->b['id']}; report in {$this->out}\n";
        foreach ($order as $id) {
            if ($this->only !== [] && !in_array($id, $this->only, true)) {
                continue;
            }
            $this->scenario($id, fn () => $this->{strtolower($id)}());
        }
        $this->scenario('clean', fn () => $this->cleanup());
        if ($this->only === [] || in_array('S15', $this->only, true)) {
            $this->scenario('S15', fn () => $this->s15());
        }

        $this->report['steps'] = $this->steps;
        $this->report['finished'] = gmdate('Y-m-d\TH:i:s\Z');
        $count = fn (?bool $p): int => count(array_filter($this->steps, static fn (array $s): bool => $s['pass'] === $p));
        $this->report['summary'] = ['passed' => $count(true), 'failed' => $count(false), 'recorded' => $count(null), 'leftovers' => count($this->report['leftovers'])];
        $file = $this->out . '/report.json';
        file_put_contents($file, json_encode($this->report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
        $s = $this->report['summary'];
        echo "\n{$s['passed']} passed, {$s['failed']} failed, {$s['recorded']} recorded, {$s['leftovers']} left over. Report: $file\n";
        foreach ($this->report['leftovers'] as $l) {
            echo "left over: $l\n";
        }
        return $s['failed'] > 0 ? 1 : 0;
    }

    private function scenario(string $id, callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->steps[] = ['id' => "$id.error", 'command' => 'scenario', 'expected' => 'no exception', 'code' => null, 'msg' => $e->getMessage(), 'reason' => null, 'kind' => 'exception', 'ms' => 0, 'pass' => false, 'note' => null];
            echo "FAIL  $id stopped: {$e->getMessage()}\n";
        }
    }
}

exit((new Suite())->run());
