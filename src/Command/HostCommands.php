<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Command;

use AllsWeb\NixiEpp\Internal\Dates;
use AllsWeb\NixiEpp\Internal\Parse;
use AllsWeb\NixiEpp\Internal\Session;
use AllsWeb\NixiEpp\Internal\Validate;
use AllsWeb\NixiEpp\Internal\Xml;
use AllsWeb\NixiEpp\NixiEppException;
use AllsWeb\NixiEpp\Result\HostActionResult;
use AllsWeb\NixiEpp\Result\HostCheckResult;
use AllsWeb\NixiEpp\Result\HostCreateResult;
use AllsWeb\NixiEpp\Result\HostEnsureResult;
use AllsWeb\NixiEpp\Result\HostInfo;
use AllsWeb\NixiEpp\Result\SetAddressesResult;

/** Host (name server) commands (RFC 5732). Use it as $client->host. */
final class HostCommands
{
    private const NS = Xml::NS_HOST;
    /** The statuses a registrar may add or remove. */
    public const CLIENT_STATUSES = ['clientDeleteProhibited', 'clientUpdateProhibited'];

    /** @internal */
    public function __construct(private readonly Session $session)
    {
    }

    private static function open(string $element): string
    {
        return '<host:' . $element . ' xmlns:host="' . self::NS . '">';
    }

    /** @param list<string> $addrs */
    private static function addrs(array $addrs): string
    {
        $xml = '';
        foreach ($addrs as $ip) {
            $xml .= Xml::el('host:addr', $ip, ' ip="' . (str_contains($ip, ':') ? 'v6' : 'v4') . '"');
        }
        return $xml;
    }

    /**
     * Which host names are not yet host objects at the registry.
     *
     * @param list<string> $names
     */
    public function check(array $names): HostCheckResult
    {
        $names = Validate::hostNames($names, 'names', false, 100);
        $res = $this->session->run('host:check', '<check>' . self::open('check') . Xml::each('host:name', $names) . '</host:check></check>');
        return new HostCheckResult($res->result(), Parse::checkItems($res->data(self::NS, 'chkData'), self::NS));
    }

    public function info(string $name): HostInfo
    {
        $name = Validate::hostName($name);
        $res = $this->session->run('host:info', '<info>' . self::open('info') . Xml::el('host:name', $name) . '</host:info></info>');
        $d = $res->data(self::NS, 'infData');
        $dates = [];
        foreach (['crDate', 'upDate', 'trDate'] as $k) {
            $dates[$k] = Dates::iso(Xml::text($d, self::NS, $k));
        }
        return new HostInfo(
            $res->result(),
            strtolower(Xml::text($d, self::NS, 'name') ?? $name),
            Xml::text($d, self::NS, 'roid'),
            Parse::statuses($d, self::NS),
            array_map([Validate::class, 'canonicalIp'], Xml::texts($d, self::NS, 'addr')),
            Xml::text($d, self::NS, 'clID'),
            Xml::text($d, self::NS, 'crID'),
            Xml::text($d, self::NS, 'upID'),
            $dates['crDate'],
            $dates['upDate'],
            $dates['trDate'],
            Parse::dates($dates),
        );
    }

    /**
     * Creates a host object. A host below a .in domain (ns1.example.in) needs its IP addresses
     * (glue); a host elsewhere (ns1.example.com) takes none.
     *
     * @param list<string> $addrs IPv4 and IPv6
     */
    public function create(string $name, array $addrs = []): HostCreateResult
    {
        $name = Validate::hostName($name);
        $ips = Validate::hostAddresses($addrs, 'addrs', $this->session->documentationAddressesAllowed());
        self::needGlue($name, $ips);
        $res = $this->session->run('host:create', '<create>' . self::open('create') . Xml::el('host:name', $name) . self::addrs($ips) . '</host:create></create>');
        $d = $res->data(self::NS, 'creData');
        $crDate = Dates::iso(Xml::text($d, self::NS, 'crDate'));
        return new HostCreateResult($res->result(), strtolower(Xml::text($d, self::NS, 'name') ?? $name), $crDate, Parse::dates(['crDate' => $crDate]));
    }

    /**
     * @param array{add?: array{addrs?: list<string>, statuses?: list<string>}, rem?: array{addrs?: list<string>, statuses?: list<string>}, chg?: array{name?: string}} $changes
     */
    public function update(string $name, array $changes): HostActionResult
    {
        $name = Validate::hostName($name);
        Validate::keys($changes, ['add', 'rem', 'chg'], 'changes');
        $xml = '';
        foreach (['add', 'rem'] as $op) {
            if (!isset($changes[$op])) {
                continue;
            }
            $c = $changes[$op];
            if (!is_array($c)) {
                throw NixiEppException::validation("changes.$op must be an array");
            }
            Validate::keys($c, ['addrs', 'statuses'], "changes.$op");
            // An address that is added must be public; one that is removed may be anything.
            $part = self::addrs(isset($c['addrs']) ? ($op === 'add' ? Validate::hostAddresses($c['addrs'], "changes.$op.addrs", $this->session->documentationAddressesAllowed()) : Validate::ips($c['addrs'], "changes.$op.addrs")) : []);
            foreach (isset($c['statuses']) ? Validate::statuses($c['statuses'], "changes.$op.statuses", self::CLIENT_STATUSES) : [] as $s) {
                $part .= '<host:status s="' . Xml::esc($s) . '"/>';
            }
            if ($part !== '') {
                $xml .= '<host:' . $op . '>' . $part . '</host:' . $op . '>';
            }
        }
        if (isset($changes['chg'])) {
            $c = $changes['chg'];
            if (!is_array($c)) {
                throw NixiEppException::validation('changes.chg must be an array');
            }
            Validate::keys($c, ['name'], 'changes.chg');
            if (isset($c['name'])) {
                $xml .= '<host:chg>' . Xml::el('host:name', Validate::hostName($c['name'], 'changes.chg.name')) . '</host:chg>';
            }
        }
        if ($xml === '') {
            throw NixiEppException::validation('changes holds nothing to change');
        }
        return new HostActionResult($this->session->run('host:update', '<update>' . self::open('update') . Xml::el('host:name', $name) . $xml . '</host:update></update>')->result(), $name);
    }

    /**
     * A host inside .in (ns1.example.in) is published through its glue, so the registry needs at
     * least one address for it (OT&E: 2308 "host ... requires glue").
     *
     * @param list<string> $addrs
     */
    private static function needGlue(string $name, array $addrs): void
    {
        if ($addrs === [] && Validate::inRegistryZone($name)) {
            throw NixiEppException::validation("$name is inside a zone of the .IN Registry, so it needs at least one IP address (glue): pass the name server's public IPv4 or IPv6 address");
        }
    }

    public function delete(string $name): HostActionResult
    {
        $name = Validate::hostName($name);
        return new HostActionResult($this->session->run('host:delete', '<delete>' . self::open('delete') . Xml::el('host:name', $name) . '</host:delete></delete>')->result(), $name);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────────────────────

    /**
     * Makes sure these host objects exist: one check, then a create (without addresses) for each
     * missing one. A host below a .in domain needs addresses: create it with create() instead.
     *
     * @param list<string> $names
     */
    public function ensure(array $names): HostEnsureResult
    {
        return $this->ensureWith(Validate::hostNames($names, 'names', false, 50), []);
    }

    /**
     * @internal ensure() with addresses for some names (used by domain setNameservers())
     * @param list<string> $names already validated
     * @param array<string, list<string>> $addrs by host name
     */
    public function ensureWith(array $names, array $addrs): HostEnsureResult
    {
        $check = $this->check($names);
        // Every missing host inside .in needs its glue: refuse before creating any of them.
        foreach ($names as $name) {
            if ($check->available($name) !== false) {
                self::needGlue($name, $addrs[$name] ?? []);
            }
        }
        $last = $check;
        $created = [];
        $existing = [];
        foreach ($names as $name) {
            $available = $check->available($name);
            if ($available === false) {
                $existing[] = $name;
                continue;
            }
            try {
                $last = $this->create($name, $addrs[$name] ?? []);
                $created[] = $name;
            } catch (NixiEppException $e) {
                // "Object exists": another worker may have created it after the check. It counts
                // as existing when it is ours; a host of another registrar is not adopted.
                if ($e->eppCode !== 2302) {
                    throw $e;
                }
                $info = $this->info($name);
                if ($info->clID === null || strcasecmp($info->clID, $this->session->clientId()) !== 0) {
                    throw $e;
                }
                $last = $info;
                $existing[] = $name;
            }
        }
        return new HostEnsureResult($last, $created, $existing);
    }

    /**
     * Sets the host's addresses to exactly this list: one info, then one update when something changes.
     *
     * @param list<string> $addrs IPv4 and IPv6
     */
    public function setAddresses(string $name, array $addrs): SetAddressesResult
    {
        $name = Validate::hostName($name);
        $wanted = Validate::hostAddresses($addrs, 'addrs', $this->session->documentationAddressesAllowed());
        self::needGlue($name, $wanted);
        $info = $this->info($name);
        $added = array_values(array_diff($wanted, $info->addrs));
        $removed = array_values(array_diff($info->addrs, $wanted));
        if ($added === [] && $removed === []) {
            return new SetAddressesResult($info, $name, [], []);
        }
        $changes = [];
        if ($added !== []) {
            $changes['add'] = ['addrs' => $added];
        }
        if ($removed !== []) {
            $changes['rem'] = ['addrs' => $removed];
        }
        return new SetAddressesResult($this->update($name, $changes), $name, $added, $removed);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['session' => $this->session];
    }
}
