<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Command;

use AllsWeb\NixiEpp\Internal\Dates;
use AllsWeb\NixiEpp\Internal\Parse;
use AllsWeb\NixiEpp\Internal\Session;
use AllsWeb\NixiEpp\Internal\Validate;
use AllsWeb\NixiEpp\Internal\Xml;
use AllsWeb\NixiEpp\NixiEppException;
use AllsWeb\NixiEpp\Result\CheckResult;
use AllsWeb\NixiEpp\Result\HostCreateResult;
use AllsWeb\NixiEpp\Result\HostInfo;
use AllsWeb\NixiEpp\Result\Result;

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

    /** @param list<string> $addresses */
    private static function addrs(array $addresses): string
    {
        $xml = '';
        foreach ($addresses as $ip) {
            $xml .= Xml::el('host:addr', $ip, ' ip="' . (str_contains($ip, ':') ? 'v6' : 'v4') . '"');
        }
        return $xml;
    }

    /**
     * Which host names are not yet host objects at the registry.
     *
     * @param list<string> $names
     */
    public function check(array $names): CheckResult
    {
        $names = Validate::hostNames($names, 'names', false, 100);
        $res = $this->session->run('host:check', '<check>' . self::open('check') . Xml::each('host:name', $names) . '</host:check></check>');
        return new CheckResult($res->result(), Parse::checkItems($res->data(self::NS, 'chkData'), self::NS, 'name'));
    }

    public function info(string $name): HostInfo
    {
        $name = Validate::hostName($name);
        $res = $this->session->run('host:info', '<info>' . self::open('info') . Xml::el('host:name', $name) . '</host:info></info>');
        $d = $res->data(self::NS, 'infData');
        return new HostInfo(
            $res->result(),
            strtolower(Xml::text($d, self::NS, 'name') ?? $name),
            Xml::text($d, self::NS, 'roid'),
            Parse::statuses($d, self::NS),
            array_map('strtolower', Xml::texts($d, self::NS, 'addr')),
            Xml::text($d, self::NS, 'clID'),
            Xml::text($d, self::NS, 'crID'),
            Dates::iso(Xml::text($d, self::NS, 'crDate')),
            Xml::text($d, self::NS, 'upID'),
            Dates::iso(Xml::text($d, self::NS, 'upDate')),
            Dates::iso(Xml::text($d, self::NS, 'trDate')),
        );
    }

    /**
     * Creates a host object. A host below a domain of this registry (ns1.example.in) needs its
     * IP addresses (glue); a host elsewhere (ns1.example.com) takes none.
     *
     * @param list<string> $addresses IPv4 and IPv6
     */
    public function create(string $name, array $addresses = []): HostCreateResult
    {
        $name = Validate::hostName($name);
        $ips = Validate::ips($addresses, 'addresses');
        $res = $this->session->run('host:create', '<create>' . self::open('create') . Xml::el('host:name', $name) . self::addrs($ips) . '</host:create></create>');
        $d = $res->data(self::NS, 'creData');
        return new HostCreateResult($res->result(), strtolower(Xml::text($d, self::NS, 'name') ?? $name), Dates::iso(Xml::text($d, self::NS, 'crDate')));
    }

    /**
     * @param array{add?: array{addresses?: list<string>, statuses?: list<string>}, rem?: array{addresses?: list<string>, statuses?: list<string>}, chg?: array{name?: string}} $changes
     */
    public function update(string $name, array $changes): Result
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
            Validate::keys($c, ['addresses', 'statuses'], "changes.$op");
            $part = self::addrs(isset($c['addresses']) ? Validate::ips($c['addresses'], "changes.$op.addresses") : []);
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
        return $this->session->run('host:update', '<update>' . self::open('update') . Xml::el('host:name', $name) . $xml . '</host:update></update>')->result();
    }

    public function delete(string $name): Result
    {
        $name = Validate::hostName($name);
        return $this->session->run('host:delete', '<delete>' . self::open('delete') . Xml::el('host:name', $name) . '</host:delete></delete>')->result();
    }
}
