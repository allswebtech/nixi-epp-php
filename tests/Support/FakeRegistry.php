<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Tests\Support;

/**
 * The state and the answers of the fake .IN registry. Only ever listens on 127.0.0.1.
 *
 * It follows the answers measured on the .IN Registry's OT&E (12 Dec 2026): errors carry the
 * standard <msg> and the detail in <value><msg>; info honours hosts="none|del|sub|all" (RFC 5731:
 * "none" leaves out the name servers); adding a name server the domain has is 2302 "#31016"; a renew with a stale curExpDate is 2004
 * ("cannot renew ... incorrect expiry date"); a renew ends the add grace period; a new domain
 * without name servers is ok + inactive; a delete in add grace purges at once (1000), any other
 * delete is 1001 with pendingDelete and server holds; a documentation address is refused (2306) and
 * a host inside .in without one too (2308 "requires glue"); contact ids are kept in lower case;
 * fees are in INR with the class "standard"; both registrars get a message when a transfer ends;
 * dates carry milliseconds; the right auth code shows a domain, auth code included, to a
 * non-sponsor. Several registrar accounts and several sessions at once are supported.
 */
final class FakeRegistry
{
    public const NS_EPP = 'urn:ietf:params:xml:ns:epp-1.0';
    public const NS_DOMAIN = 'urn:ietf:params:xml:ns:domain-1.0';
    public const NS_CONTACT = 'urn:ietf:params:xml:ns:contact-1.0';
    public const NS_HOST = 'urn:ietf:params:xml:ns:host-1.0';
    public const NS_SECDNS = 'urn:ietf:params:xml:ns:secDNS-1.1';
    public const NS_RGP = 'urn:ietf:params:xml:ns:rgp-1.0';
    public const NS_FEE = 'urn:ietf:params:xml:ns:fee-0.7';
    public const NS_IDN = 'urn:ietf:params:xml:ns:idn-1.0';
    public const NS_LAUNCH = 'urn:ietf:params:xml:ns:launch-1.0';
    public const OTHER = 'other_in';

    /** @var array<string, array<string, mixed>> */
    public array $domains = [];
    /** @var array<string, array<string, mixed>> */
    public array $contacts = [];
    /** @var array<string, array<string, mixed>> */
    public array $hosts = [];
    /** @var array<string, list<array{id: string, date: string, msg: string, data: string}>> per registrar */
    public array $queues = [];
    /** The registrar of the session being answered. */
    private string $clid = '';
    private int $roid = 1000;
    private int $msgId = 41;

    /**
     * @param array<string, string> $accounts password by client id; the first one owns the seeded objects
     * @param list<string> $ext
     */
    public function __construct(public array $accounts, public string $state, public array $ext, string $seed = '')
    {
        $me = (string) array_key_first($accounts);
        $now = time();
        $this->contacts['other_1'] = ['id' => 'other_1', 'clID' => self::OTHER, 'name' => 'Other Owner', 'cc' => 'IN', 'email' => 'other@example.in', 'voice' => '+91.1111111111', 'authInfo' => 'Other-Contact1', 'crDate' => $now];
        $this->domains['foreign-example.in'] = $this->newDomain('foreign-example.in', self::OTHER, 'other_1', $now - 86400 * 400, $now + 86400 * 330, 'Foreign-Auth1');
        $this->domains['incoming-example.in'] = $this->newDomain('incoming-example.in', $me, 'other_1', $now - 86400 * 400, $now + 86400 * 330, 'Incoming-Auth1');
        $this->domains['incoming-example.in']['transfer'] = ['status' => 'pending', 'reID' => self::OTHER, 'reDate' => $now - 3600, 'acID' => $me, 'acDate' => $now + 86400 * 5];
        $this->domains['incoming-example.in']['statuses'] = ['pendingTransfer'];
        $this->queue($me, 'Transfer requested.', $this->trnData('incoming-example.in'), $now - 7200);
        $this->queue($me, 'Domain auto-renewed.', '', $now - 3600);
        if ($seed === 'readme') {
            $this->seedReadme($me, $now);
        }
    }

    /** What the README's examples assume the registrar's account holds. */
    private function seedReadme(string $me, int $now): void
    {
        foreach (['example_7k2q9zbd', 'example_owner2', 'example_tech0001', 'example_oldtech1'] as $id) {
            $this->contacts[$id] = ['id' => $id, 'clID' => $me, 'name' => 'Asha Rao', 'org' => 'Example Pvt Ltd', 'street' => ['12 MG Road'], 'city' => 'Bengaluru',
                'sp' => 'Karnataka', 'pc' => '560001', 'cc' => 'IN', 'voice' => '+91.8012345678', 'email' => 'asha@example.in', 'authInfo' => 'Contact-Auth-1', 'crDate' => $now - 86400 * 400];
        }
        foreach (['ns1.example.net', 'ns2.example.net', 'ns3.example.net'] as $h) {
            $this->hosts[$h] = ['name' => $h, 'addrs' => [], 'clID' => $me, 'crDate' => $now - 86400 * 400];
        }
        $d = $this->newDomain('example.in', $me, 'example_7k2q9zbd', $now - 86400 * 400, $now + 86400 * 330, 'Example-Auth-1');
        $d['contacts'] = ['admin' => ['example_7k2q9zbd'], 'tech' => ['example_7k2q9zbd', 'example_oldtech1'], 'billing' => ['example_7k2q9zbd']];
        $d['ns'] = ['ns1.example.net', 'ns2.example.net'];
        $this->domains['example.in'] = $d;
        $this->domains['example-transfer.in'] = $this->newDomain('example-transfer.in', self::OTHER, 'other_1', $now - 86400 * 400, $now + 86400 * 330, 'code-from-the-owner');
        foreach (['example-away1.in', 'example-away2.in'] as $n) {
            $this->domains[$n] = $this->newDomain($n, $me, 'example_7k2q9zbd', $now - 86400 * 400, $now + 86400 * 330, 'Away-Auth-1');
            $this->domains[$n]['transfer'] = ['status' => 'pending', 'reID' => self::OTHER, 'reDate' => $now - 3600, 'acID' => $me, 'acDate' => $now + 86400 * 5];
            $this->domains[$n]['statuses'] = ['pendingTransfer'];
        }
    }

    private function queue(string $clid, string $msg, string $data, ?int $at = null): void
    {
        $this->queues[$clid][] = ['id' => (string) ++$this->msgId, 'date' => self::iso($at ?? time()), 'msg' => $msg, 'data' => $data];
    }

    /** @return array<string, mixed> */
    private function newDomain(string $name, string $clid, string $registrant, int $cr, int $ex, string $auth): array
    {
        return ['name' => $name, 'roid' => 'DO_' . md5((string) ++$this->roid) . '-NIXI', 'clID' => $clid, 'registrant' => $registrant, 'contacts' => [],
            'ns' => [], 'statuses' => ['ok'], 'crDate' => $cr, 'exDate' => $ex, 'authInfo' => $auth, 'ds' => [], 'rgp' => [], 'transfer' => null];
    }

    /** ISO 8601 UTC with milliseconds, as the registry writes them. */
    public static function iso(int $t): string
    {
        return gmdate('Y-m-d\TH:i:s', $t) . '.' . str_pad((string) (crc32((string) $t) % 1000), 3, '0', STR_PAD_LEFT) . 'Z';
    }

    public function greeting(): string
    {
        $ext = '';
        foreach ($this->ext as $e) {
            $ext .= '<extURI>' . $e . '</extURI>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="no"?><epp xmlns="' . self::NS_EPP . '"><greeting>'
            . '<svID>nixi EPP Server - test</svID><svDate>' . self::iso(time()) . '</svDate><svcMenu><version>1.0</version><lang>en</lang>'
            . '<objURI>' . self::NS_DOMAIN . '</objURI><objURI>' . self::NS_CONTACT . '</objURI><objURI>' . self::NS_HOST . '</objURI>'
            . ($ext !== '' ? '<svcExtension>' . $ext . '</svcExtension>' : '') . '</svcMenu>'
            . '<dcp><access><all/></access><statement><purpose><admin/><prov/></purpose><recipient><ours/><public/></recipient><retention><stated/></retention></statement></dcp>'
            . '</greeting></epp>';
    }

    /** UTF-8 read as Latin-1 and written out as UTF-8 again: how the registry echoes a U-label. */
    public static function mojibake(string $s): string
    {
        $out = '';
        foreach (str_split($s) as $ch) {
            $b = ord($ch);
            $out .= $b < 0x80 ? $ch : chr(0xC0 | ($b >> 6)) . chr(0x80 | ($b & 0x3F));
        }
        return $out;
    }

    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private const MESSAGES = [
        1000 => 'Command completed successfully', 1001 => 'Command completed successfully; action pending',
        1300 => 'Command completed successfully; no messages', 1301 => 'Command completed successfully; ack to dequeue',
        1500 => 'Command completed successfully; ending session', 2001 => 'Command syntax error', 2002 => 'Command use error',
        2003 => 'Required parameter missing', 2004 => 'Parameter value range error', 2005 => 'Parameter value syntax error',
        2101 => 'Unimplemented command', 2106 => 'Object is not eligible for transfer', 2200 => 'Authentication error',
        2201 => 'Authorization error', 2202 => 'Invalid authorization information', 2300 => 'Object pending transfer',
        2301 => 'Object not pending transfer', 2302 => 'Object exists', 2303 => 'Object does not exist',
        2304 => 'Object status prohibits operation', 2305 => 'Object association prohibits operation',
        2306 => 'Parameter value policy error', 2307 => 'Unimplemented object service', 2308 => 'Data management policy violation',
        2400 => 'Command failed', 2500 => 'Command failed; server closing connection',
        2501 => 'Authentication error; server closing connection', 2502 => 'Session limit exceeded; server closing connection',
    ];

    public static function response(int $code, ?string $clTRID, string $resData = '', string $ext = '', string $extra = '', ?string $msg = null): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="no"?><epp xmlns="' . self::NS_EPP . '"><response>'
            . '<result code="' . $code . '"><msg>' . self::esc($msg ?? self::MESSAGES[$code] ?? 'Result') . '</msg>' . $extra . '</result>'
            . ($resData !== '' && !str_starts_with($resData, '<msgQ') ? '<resData>' . $resData . '</resData>' : $resData)
            . ($ext !== '' ? '<extension>' . $ext . '</extension>' : '')
            . '<trID>' . ($clTRID !== null ? '<clTRID>' . self::esc($clTRID) . '</clTRID>' : '') . '<svTRID>SV-' . bin2hex(random_bytes(6)) . '</svTRID></trID>'
            . '</response></epp>';
    }

    /**
     * Answers one command.
     *
     * @param array{loggedIn: bool, peerCn: ?string, clid: ?string} $session
     * @return array{xml: string, close: bool}
     */
    public function handle(\DOMDocument $doc, array &$session, ?string $clTRID): array
    {
        $x = new \DOMXPath($doc);
        foreach (['e' => self::NS_EPP, 'domain' => self::NS_DOMAIN, 'contact' => self::NS_CONTACT, 'host' => self::NS_HOST, 'secDNS' => self::NS_SECDNS, 'rgp' => self::NS_RGP, 'fee' => self::NS_FEE, 'idn' => self::NS_IDN] as $p => $u) {
            $x->registerNamespace($p, $u);
        }
        if ($x->query('/e:epp/e:hello')->length > 0) {
            return ['xml' => $this->greeting(), 'close' => false];
        }
        $cmd = $x->query('/e:epp/e:command/*[1]')->item(0);
        if (!$cmd instanceof \DOMElement) {
            return ['xml' => self::response(2001, $clTRID), 'close' => false];
        }
        $verb = $cmd->localName;
        if ($verb === 'login') {
            return ['xml' => $this->login($x, $session, $clTRID), 'close' => false];
        }
        if (!$session['loggedIn']) {
            return ['xml' => self::response(2002, $clTRID, '', '', '', 'Command use error: not logged in'), 'close' => false];
        }
        $this->clid = (string) $session['clid'];
        if ($verb === 'logout') {
            $session['loggedIn'] = false;
            return ['xml' => self::response(1500, $clTRID), 'close' => true];
        }
        if ($verb === 'poll') {
            return ['xml' => $this->poll($cmd, $clTRID), 'close' => false];
        }
        $obj = $x->query('*[1]', $cmd)->item(0);
        if (!$obj instanceof \DOMElement) {
            return ['xml' => self::response(2001, $clTRID), 'close' => false];
        }
        $ns = $obj->namespaceURI;
        try {
            $xml = match (true) {
                $ns === self::NS_DOMAIN => $this->domain($verb, $cmd, $obj, $x, $clTRID),
                $ns === self::NS_CONTACT => $this->contact($verb, $obj, $x, $clTRID),
                $ns === self::NS_HOST => $this->host($verb, $obj, $x, $clTRID),
                default => self::response(2307, $clTRID),
            };
        } catch (EppFault $f) {
            // As the registry does: the standard text in <msg>, the detail in <value><msg>.
            $extra = $f->extra !== '' ? $f->extra
                : ($f->getMessage() !== '' ? '<value><msg>' . self::esc($f->getMessage()) . '</msg></value>' : '');
            $xml = self::response($f->eppCode, $clTRID, '', '', $extra);
        }
        return ['xml' => $xml, 'close' => false];
    }

    /** @param array{loggedIn: bool, peerCn: ?string, clid: ?string} $session */
    private function login(\DOMXPath $x, array &$session, ?string $clTRID): string
    {
        $clid = trim((string) $x->evaluate('string(/e:epp/e:command/e:login/e:clID)'));
        $pw = (string) $x->evaluate('string(/e:epp/e:command/e:login/e:pw)');
        if ($session['loggedIn']) {
            return self::response(2002, $clTRID, '', '', '', 'Command use error: already logged in');
        }
        if ($session['peerCn'] !== null && strcasecmp($session['peerCn'], $clid) !== 0) {
            return self::response(2200, $clTRID, '', '', '', 'clID provided does not match certificate commonName field');
        }
        if (!isset($this->accounts[$clid]) || $pw !== $this->accounts[$clid]) {
            return self::response(2200, $clTRID, '', '', '', 'Authentication error');
        }
        foreach ($x->query('/e:epp/e:command/e:login/e:svcs/e:svcExtension/e:extURI') as $e) {
            if (!in_array(trim($e->textContent), $this->ext, true)) {
                return self::response(2307, $clTRID, '', '', '', 'Unimplemented extension ' . trim($e->textContent));
            }
        }
        $newPw = $x->query('/e:epp/e:command/e:login/e:newPW')->item(0);
        if ($newPw !== null) {
            $this->accounts[$clid] = $newPw->textContent;
        }
        $session['loggedIn'] = true;
        $session['clid'] = $clid;
        $q = $this->queues[$clid] ?? [];
        return self::response(1000, $clTRID, '<msgQ count="' . count($q) . '" id="' . ($q[0]['id'] ?? '0') . '"/>');
    }

    private function poll(\DOMElement $cmd, ?string $clTRID): string
    {
        $op = $cmd->getAttribute('op');
        $q = $this->queues[$this->clid] ?? [];
        if ($op === 'req') {
            if ($q === []) {
                return self::response(1300, $clTRID);
            }
            $m = $q[0];
            return self::response(1301, $clTRID, '<msgQ count="' . count($q) . '" id="' . $m['id'] . '"><qDate>' . $m['date'] . '</qDate><msg>' . self::esc($m['msg']) . '</msg></msgQ>'
                . ($m['data'] !== '' ? '<resData>' . $m['data'] . '</resData>' : ''));
        }
        if ($op === 'ack') {
            $id = $cmd->getAttribute('msgID');
            foreach ($q as $i => $m) {
                if ($m['id'] === $id) {
                    array_splice($q, $i, 1);
                    $this->queues[$this->clid] = $q;
                    return self::response(1000, $clTRID, '<msgQ count="' . count($q) . '" id="' . $id . '"/>');
                }
            }
            return self::response(2303, $clTRID, '', '', '', 'Message not found');
        }
        return self::response(2005, $clTRID);
    }

    private static function text(\DOMXPath $x, string $q, \DOMNode $ctx): string
    {
        return trim((string) $x->evaluate('string(' . $q . ')', $ctx));
    }

    /** @return list<string> */
    private static function texts(\DOMXPath $x, string $q, \DOMNode $ctx): array
    {
        $out = [];
        foreach ($x->query($q, $ctx) as $n) {
            $out[] = trim($n->textContent);
        }
        return $out;
    }

    /** @param array<string, mixed> $d */
    private function sponsor(array $d): void
    {
        if ($d['clID'] !== $this->clid) {
            throw new EppFault(2201, 'Authorization error: not the sponsoring registrar');
        }
    }

    /** @return array<string, mixed> */
    private function domainOf(string $name): array
    {
        if (!isset($this->domains[$name])) {
            throw new EppFault(2303, '#20008 - domain object not found using search term');
        }
        return $this->domains[$name];
    }

    /** The statuses a domain shows for its name servers. @param array<string, mixed> $d */
    private static function nsStatus(array $d): array
    {
        $st = array_values(array_diff($d['statuses'], ['inactive']));
        if ($st === []) {
            $st = ['ok'];
        }
        if ($d['ns'] === []) {
            $st[] = 'inactive'; // also beside pendingDelete (OT&E)
        }
        return $st;
    }

    private function feeChk(\DOMXPath $x, \DOMElement $cmd): string
    {
        $ext = $x->query('../e:extension/fee:check', $cmd)->item(0);
        if ($ext === null || !in_array(self::NS_FEE, $this->ext, true)) {
            return '';
        }
        $out = '<fee:chkData xmlns:fee="' . self::NS_FEE . '">';
        foreach ($x->query('fee:domain', $ext) as $d) {
            $name = self::text($x, 'fee:name', $d);
            $command = self::text($x, 'fee:command', $d);
            $period = self::text($x, 'fee:period', $d);
            // OT&E: 500 INR for create, renew and transfer, 1500 INR for a restore, class "standard".
            $fees = str_starts_with($name, 'premium')
                ? '<fee:fee description="Registration fee" refundable="1" grace-period="P5D">100.00</fee:fee><fee:fee description="Premium fee" refundable="0">50.50</fee:fee>'
                : '<fee:fee description="Domain ' . self::esc($command) . ' (per year)" refundable="1" grace-period="P5D">' . ($command === 'restore' ? '1500.00' : '500.00') . '</fee:fee>';
            $out .= '<fee:cd><fee:name>' . self::esc($name) . '</fee:name><fee:currency>INR</fee:currency><fee:command>' . self::esc($command) . '</fee:command>'
                . ($period !== '' ? '<fee:period unit="y">' . self::esc($period) . '</fee:period>' : '') . $fees
                . '<fee:class>' . (str_starts_with($name, 'premium') ? 'premium' : 'standard') . '</fee:class></fee:cd>';
        }
        return $out . '</fee:chkData>';
    }

    private function trnData(string $name): string
    {
        $d = $this->domains[$name];
        $t = $d['transfer'];
        return '<domain:trnData xmlns:domain="' . self::NS_DOMAIN . '"><domain:name>' . self::esc($name) . '</domain:name><domain:trStatus>' . $t['status'] . '</domain:trStatus>'
            . '<domain:reID>' . self::esc($t['reID']) . '</domain:reID><domain:reDate>' . self::iso($t['reDate']) . '</domain:reDate>'
            . '<domain:acID>' . self::esc($t['acID']) . '</domain:acID><domain:acDate>' . self::iso($t['acDate']) . '</domain:acDate>'
            . '<domain:exDate>' . self::iso($d['exDate']) . '</domain:exDate></domain:trnData>';
    }

    private function domain(string $verb, \DOMElement $cmd, \DOMElement $obj, \DOMXPath $x, ?string $clTRID): string
    {
        $D = self::NS_DOMAIN;
        $name = strtolower(self::text($x, 'domain:name', $obj));
        if ($verb === 'transfer') {
            return $this->transfer($cmd->getAttribute('op'), $name, $obj, $x, $clTRID);
        }
        if ($verb === 'check') {
            $cd = '';
            foreach (self::texts($x, 'domain:name', $obj) as $n) {
                $n = strtolower($n);
                $taken = isset($this->domains[$n]) || str_starts_with($n, 'reserved-');
                $cd .= '<domain:cd><domain:name avail="' . ($taken ? '0' : '1') . '">' . self::esc($n) . '</domain:name>'
                    . ($taken ? '<domain:reason>' . (isset($this->domains[$n]) ? 'In use' : 'Reserved') . '</domain:reason>' : '') . '</domain:cd>';
            }
            return self::response(1000, $clTRID, '<domain:chkData xmlns:domain="' . $D . '">' . $cd . '</domain:chkData>', $this->feeChk($x, $cmd));
        }
        if ($verb === 'info') {
            $d = $this->domainOf($name);
            $given = self::text($x, 'domain:authInfo/domain:pw', $obj);
            if ($given !== '' && $given !== $d['authInfo']) {
                throw new EppFault(2202, 'Invalid authorization information');
            }
            $full = $d['clID'] === $this->clid || $given !== '';
            $st = '';
            foreach (self::nsStatus($d) as $s) {
                $st .= '<domain:status s="' . $s . '"/>';
            }
            $contacts = '';
            foreach ($d['contacts'] as $type => $ids) {
                foreach ($ids as $id) {
                    $contacts .= '<domain:contact type="' . $type . '">' . self::esc($id) . '</domain:contact>';
                }
            }
            // RFC 5731 hosts attribute: "all" (default) both, "del" name servers, "sub" subordinate
            // hosts, "none" neither.
            $hostsAttr = $x->query('domain:name', $obj)->item(0)?->getAttribute('hosts') ?: 'all';
            $ns = '';
            foreach (in_array($hostsAttr, ['all', 'del'], true) ? $d['ns'] : [] as $h) {
                $ns .= '<domain:hostObj>' . self::esc($h) . '</domain:hostObj>';
            }
            $sub = '';
            foreach (in_array($hostsAttr, ['all', 'sub'], true) ? $this->hosts : [] as $h) {
                if (str_ends_with($h['name'], '.' . $name)) {
                    $sub .= '<domain:host>' . self::esc($h['name']) . '</domain:host>';
                }
            }
            $res = '<domain:infData xmlns:domain="' . $D . '"><domain:name>' . self::esc($name) . '</domain:name><domain:roid>' . $d['roid'] . '</domain:roid>' . $st
                . '<domain:registrant>' . self::esc($d['registrant']) . '</domain:registrant>' . $contacts
                . ($ns !== '' ? '<domain:ns>' . $ns . '</domain:ns>' : '') . $sub
                . '<domain:clID>' . self::esc($d['clID']) . '</domain:clID><domain:crID>' . self::esc($d['clID']) . '</domain:crID>'
                . '<domain:crDate>' . self::iso($d['crDate']) . '</domain:crDate><domain:exDate>' . self::iso($d['exDate']) . '</domain:exDate>'
                . ($full ? '<domain:authInfo><domain:pw>' . self::esc($d['authInfo']) . '</domain:pw></domain:authInfo>' : '') . '</domain:infData>';
            $ext = '';
            if ($d['ds'] !== []) {
                $ext .= '<secDNS:infData xmlns:secDNS="' . self::NS_SECDNS . '">';
                foreach ($d['ds'] as $ds) {
                    $ext .= '<secDNS:dsData><secDNS:keyTag>' . $ds[0] . '</secDNS:keyTag><secDNS:alg>' . $ds[1] . '</secDNS:alg><secDNS:digestType>' . $ds[2] . '</secDNS:digestType><secDNS:digest>' . $ds[3] . '</secDNS:digest></secDNS:dsData>';
                }
                $ext .= '</secDNS:infData>';
            }
            if ($d['rgp'] !== []) {
                $ext .= '<rgp:infData xmlns:rgp="' . self::NS_RGP . '">';
                foreach ($d['rgp'] as $r) {
                    $ext .= '<rgp:rgpStatus s="' . $r . '"/>';
                }
                $ext .= '</rgp:infData>';
            }
            return self::response(1000, $clTRID, $res, $ext);
        }
        if ($verb === 'create') {
            if (isset($this->domains[$name])) {
                throw new EppFault(2302, 'Object exists: this domain name already exists in the registry');
            }
            if (str_starts_with($name, 'reserved-')) {
                throw new EppFault(2308, 'registration of domain ' . $name . ' is restricted by policy "Reserved"');
            }
            // OT&E: the table "hi" is the registry's hin_deva. Under .in it is refused (2004 "idn table
            // hin_deva invalid for this tld"); under .भारत it is a table, and a label holding
            // Devanagari digits (or ASCII) is refused, the U-label quoted garbled. Without the idn
            // extension an IDN under .in is 2004 "idn_table required for idn" (OT&E run 2).
            $table = self::text($x, '../e:extension/idn:data/idn:table', $cmd);
            $uname = self::text($x, '../e:extension/idn:data/idn:uname', $cmd);
            $regTable = $table === 'hi' ? 'hin_deva' : $table;
            if ($table === '' && str_contains($name, 'xn--')) {
                throw new EppFault(2004, 'idn_table required for idn');
            }
            if ($table !== '' && str_ends_with($name, '.in')) {
                throw new EppFault(2004, "idn table $regTable invalid for this tld");
            }
            if ($table !== '' && !preg_match('/^[\x{0900}-\x{0963}\x{0970}-\x{097F}]+\.भारत$/u', $uname)) {
                throw new EppFault(2004, 'invalid idn "' . self::mojibake($uname) . '" for table "' . $regTable . '"');
            }
            $registrant = strtolower(self::text($x, 'domain:registrant', $obj));
            if (!isset($this->contacts[$registrant])) {
                throw new EppFault(2303, 'domain registrant references a nonexistent contact id');
            }
            $contacts = [];
            foreach ($x->query('domain:contact', $obj) as $c) {
                /** @var \DOMElement $c */
                $id = strtolower(trim($c->textContent));
                if (!isset($this->contacts[$id])) {
                    throw new EppFault(2303, '#20004 - contact object not found using search term');
                }
                $contacts[$c->getAttribute('type')][] = $id;
            }
            $ns = array_map('strtolower', self::texts($x, 'domain:ns/domain:hostObj', $obj));
            foreach ($ns as $h) {
                if (!isset($this->hosts[$h])) {
                    throw new EppFault(2308, 'host association mapping references a nonexistent host name');
                }
            }
            $years = (int) (self::text($x, 'domain:period', $obj) ?: 1);
            $now = time();
            $d = $this->newDomain($name, $this->clid, $registrant, $now, (int) strtotime("+$years years", $now), self::text($x, 'domain:authInfo/domain:pw', $obj));
            $d['contacts'] = $contacts;
            $d['ns'] = $ns;
            $d['uname'] = $uname;
            // A name starting "aged-" behaves like a domain past its add grace period.
            $d['rgp'] = str_starts_with($name, 'aged-') ? [] : ['addPeriod'];
            foreach ($x->query('../e:extension/secDNS:create/secDNS:dsData', $cmd) as $ds) {
                $d['ds'][] = [self::text($x, 'secDNS:keyTag', $ds), self::text($x, 'secDNS:alg', $ds), self::text($x, 'secDNS:digestType', $ds), self::text($x, 'secDNS:digest', $ds)];
            }
            if (str_starts_with($name, 'premium') && $x->query('../e:extension/fee:create', $cmd)->length === 0) {
                throw new EppFault(2004, 'Must pass Fee extension data to complete this operation');
            }
            $this->domains[$name] = $d;
            $pending = str_starts_with($name, 'pending');
            return self::response($pending ? 1001 : 1000, $clTRID, '<domain:creData xmlns:domain="' . $D . '"><domain:name>' . self::esc($name) . '</domain:name><domain:crDate>' . self::iso($now) . '</domain:crDate><domain:exDate>' . self::iso($d['exDate']) . '</domain:exDate></domain:creData>');
        }
        if ($verb === 'renew') {
            $d = $this->domainOf($name);
            $this->sponsor($d);
            $given = self::text($x, 'domain:curExpDate', $obj);
            if ($given !== gmdate('Y-m-d', $d['exDate'])) {
                throw new EppFault(2004, "cannot renew $name - incorrect expiry date: " . gmdate('Y-m-d H:i:s', $d['exDate']) . '.659237 vs ' . $given . ' 00:00:00');
            }
            $years = (int) (self::text($x, 'domain:period', $obj) ?: 1);
            $d['exDate'] = (int) strtotime("+$years years", $d['exDate']);
            // A renew ends the add grace period (OT&E: rgp renewPeriod alone afterwards).
            $d['rgp'] = ['renewPeriod'];
            $this->domains[$name] = $d;
            return self::response(1000, $clTRID, '<domain:renData xmlns:domain="' . $D . '"><domain:name>' . self::esc($name) . '</domain:name><domain:exDate>' . self::iso($d['exDate']) . '</domain:exDate></domain:renData>');
        }
        if ($verb === 'delete') {
            $d = $this->domainOf($name);
            $this->sponsor($d);
            foreach ($this->hosts as $h) {
                if (str_ends_with($h['name'], '.' . $name)) {
                    throw new EppFault(2305, 'Object association prohibits operation: the domain has subordinate hosts');
                }
            }
            if (in_array('clientDeleteProhibited', $d['statuses'], true)) {
                throw new EppFault(2304);
            }
            if (in_array('addPeriod', $d['rgp'], true)) {
                unset($this->domains[$name]); // purged at once
                return self::response(1000, $clTRID);
            }
            // Any other delete is pending (OT&E: 1001), with the registry's holds.
            $d['statuses'] = ['serverUpdateProhibited', 'serverTransferProhibited', 'serverHold', 'pendingDelete'];
            $d['rgp'] = ['redemptionPeriod'];
            $this->domains[$name] = $d;
            return self::response(1001, $clTRID);
        }
        if ($verb === 'update') {
            $d = $this->domainOf($name);
            $this->sponsor($d);
            $restore = $x->query('../e:extension/rgp:update/rgp:restore', $cmd)->item(0);
            if ($restore instanceof \DOMElement) {
                if (!in_array('redemptionPeriod', $d['rgp'], true) && !in_array('pendingRestore', $d['rgp'], true)) {
                    throw new EppFault(2304, 'Object status prohibits operation: not in redemption period');
                }
                if ($restore->getAttribute('op') === 'request') {
                    $d['rgp'] = ['pendingRestore'];
                    $d['statuses'] = ['ok'];
                } else {
                    $d['rgp'] = [];
                    $d['statuses'] = ['ok'];
                }
                $this->domains[$name] = $d;
                return self::response(1000, $clTRID, '', '<rgp:upData xmlns:rgp="' . self::NS_RGP . '"><rgp:rgpStatus s="' . ($d['rgp'][0] ?? 'ok') . '"/></rgp:upData>');
            }
            // The registry's order: removals, then changes, then additions.
            foreach (['rem', 'add'] as $op) {
                foreach (array_map('strtolower', self::texts($x, "domain:$op/domain:ns/domain:hostObj", $obj)) as $h) {
                    if ($op === 'add') {
                        if (!isset($this->hosts[$h])) {
                            throw new EppFault(2308, 'host association mapping references a nonexistent host name');
                        }
                        if (in_array($h, $d['ns'], true)) {
                            throw new EppFault(2302, '#31016 - domain - host association already exists');
                        }
                        $d['ns'][] = $h;
                    } else {
                        $d['ns'] = array_values(array_diff($d['ns'], [$h]));
                    }
                }
                foreach ($x->query("domain:$op/domain:contact", $obj) as $c) {
                    /** @var \DOMElement $c */
                    $type = $c->getAttribute('type');
                    $id = strtolower(trim($c->textContent));
                    if ($op === 'add') {
                        if (in_array($id, $d['contacts'][$type] ?? [], true)) {
                            throw new EppFault(2302, 'domain - contact association already exists');
                        }
                        $d['contacts'][$type][] = $id;
                    } else {
                        $d['contacts'][$type] = array_values(array_diff($d['contacts'][$type] ?? [], [$id]));
                        if ($d['contacts'][$type] === []) {
                            unset($d['contacts'][$type]);
                        }
                    }
                }
                foreach ($x->query("domain:$op/domain:status", $obj) as $s) {
                    /** @var \DOMElement $s */
                    $st = $s->getAttribute('s');
                    if ($op === 'add') {
                        if (in_array($st, $d['statuses'], true)) {
                            throw new EppFault(2302, 'EPP domain status code already present');
                        }
                        $d['statuses'] = array_values(array_diff([...$d['statuses'], $st], ['ok']));
                    } else {
                        $d['statuses'] = array_values(array_diff($d['statuses'], [$st])) ?: ['ok'];
                    }
                }
                if ($op === 'rem') {
                    $registrant = strtolower(self::text($x, 'domain:chg/domain:registrant', $obj));
                    if ($registrant !== '') {
                        $d['registrant'] = $registrant;
                    }
                    $pw = self::text($x, 'domain:chg/domain:authInfo/domain:pw', $obj);
                    if ($pw !== '') {
                        $d['authInfo'] = $pw;
                    }
                }
            }
            foreach ($x->query('../e:extension/secDNS:update/secDNS:rem/secDNS:all', $cmd) as $all) {
                $d['ds'] = [];
            }
            foreach ($x->query('../e:extension/secDNS:update/secDNS:rem/secDNS:dsData', $cmd) as $ds) {
                $tag = self::text($x, 'secDNS:keyTag', $ds);
                $d['ds'] = array_values(array_filter($d['ds'], static fn (array $r): bool => $r[0] !== $tag));
            }
            foreach ($x->query('../e:extension/secDNS:update/secDNS:add/secDNS:dsData', $cmd) as $ds) {
                $d['ds'][] = [self::text($x, 'secDNS:keyTag', $ds), self::text($x, 'secDNS:alg', $ds), self::text($x, 'secDNS:digestType', $ds), self::text($x, 'secDNS:digest', $ds)];
            }
            $this->domains[$name] = $d;
            return self::response(1000, $clTRID);
        }
        return self::response(2101, $clTRID);
    }

    private function transfer(string $op, string $name, \DOMElement $obj, \DOMXPath $x, ?string $clTRID): string
    {
        $d = $this->domainOf($name);
        $now = time();
        if ($op === 'request') {
            if ($d['clID'] === $this->clid) {
                throw new EppFault(2106);
            }
            if (self::text($x, 'domain:authInfo/domain:pw', $obj) !== $d['authInfo']) {
                throw new EppFault(2202);
            }
            if (in_array('clientTransferProhibited', $d['statuses'], true)) {
                throw new EppFault(2304, 'Object status prohibits operation: clientTransferProhibited');
            }
            if (($d['transfer']['status'] ?? null) === 'pending') {
                throw new EppFault(2300);
            }
            $d['transfer'] = ['status' => 'pending', 'reID' => $this->clid, 'reDate' => $now, 'acID' => $d['clID'], 'acDate' => $now + 86400 * 5];
            $d['statuses'] = ['pendingTransfer'];
            $this->domains[$name] = $d;
            $this->queue($d['clID'], "Transfer request ($name / {$d['roid']}).", $this->trnData($name));
            return self::response(1001, $clTRID, $this->trnData($name));
        }
        if ($d['transfer'] === null) {
            throw new EppFault(2301);
        }
        if ($op === 'query') {
            if ($d['clID'] !== $this->clid && $d['transfer']['reID'] !== $this->clid && self::text($x, 'domain:authInfo/domain:pw', $obj) !== $d['authInfo']) {
                throw new EppFault(2201);
            }
            return self::response(1000, $clTRID, $this->trnData($name));
        }
        if ($d['transfer']['status'] !== 'pending') {
            throw new EppFault(2301);
        }
        if ($op === 'cancel') {
            if ($d['transfer']['reID'] !== $this->clid) {
                throw new EppFault(2201);
            }
            $d['transfer']['status'] = 'clientCancelled';
        } elseif ($op === 'approve' || $op === 'reject') {
            $this->sponsor($d);
            $d['transfer']['status'] = $op === 'approve' ? 'clientApproved' : 'clientRejected';
            if ($op === 'approve') {
                $d['clID'] = $d['transfer']['reID'];
                $d['authInfo'] = 'Moved-' . bin2hex(random_bytes(4));
                $d['rgp'] = ['transferPeriod'];
            }
        } else {
            return self::response(2005, $clTRID);
        }
        $d['statuses'] = ['ok'];
        $this->domains[$name] = $d;
        // Both registrars hear how it ended (OT&E: REJECTED, COMPLETED, ABORTED).
        $word = ['clientRejected' => 'REJECTED', 'clientApproved' => 'COMPLETED', 'clientCancelled' => 'ABORTED'][$d['transfer']['status']];
        foreach ([$d['transfer']['reID'], $d['transfer']['acID']] as $to) {
            $this->queue($to, "Transfer of domain: $name has been $word", $this->trnData($name));
        }
        return self::response(1000, $clTRID, $this->trnData($name));
    }

    private function contact(string $verb, \DOMElement $obj, \DOMXPath $x, ?string $clTRID): string
    {
        $C = self::NS_CONTACT;
        // The registry keeps contact ids in lower case and answers with that form (OT&E).
        $id = strtolower(self::text($x, 'contact:id', $obj));
        if ($verb === 'check') {
            $cd = '';
            foreach (self::texts($x, 'contact:id', $obj) as $i) {
                $cd .= '<contact:cd><contact:id avail="' . (isset($this->contacts[strtolower($i)]) ? '0' : '1') . '">' . self::esc($i) . '</contact:id></contact:cd>';
            }
            return self::response(1000, $clTRID, '<contact:chkData xmlns:contact="' . $C . '">' . $cd . '</contact:chkData>');
        }
        if ($verb === 'create') {
            if (isset($this->contacts[$id])) {
                throw new EppFault(2302, 'non-unique contact-id');
            }
            $p = $x->query('contact:postalInfo[@type="int"]', $obj)->item(0);
            if ($p === null) {
                throw new EppFault(2003, 'Required parameter missing: postalInfo');
            }
            foreach ($x->query('.//*', $p) as $el) {
                if (preg_match('/[^\x20-\x7E]/', $el->textContent)) {
                    throw new EppFault(2005, 'string contains non-ASCII characters');
                }
            }
            $this->contacts[$id] = [
                'id' => $id, 'clID' => $this->clid, 'name' => self::text($x, 'contact:name', $p), 'org' => self::text($x, 'contact:org', $p),
                'street' => self::texts($x, 'contact:addr/contact:street', $p), 'city' => self::text($x, 'contact:addr/contact:city', $p),
                'sp' => self::text($x, 'contact:addr/contact:sp', $p), 'pc' => self::text($x, 'contact:addr/contact:pc', $p),
                'cc' => self::text($x, 'contact:addr/contact:cc', $p), 'voice' => self::text($x, 'contact:voice', $obj),
                'fax' => self::text($x, 'contact:fax', $obj), 'email' => self::text($x, 'contact:email', $obj),
                'authInfo' => self::text($x, 'contact:authInfo/contact:pw', $obj), 'crDate' => time(),
            ];
            return self::response(1000, $clTRID, '<contact:creData xmlns:contact="' . $C . '"><contact:id>' . self::esc($id) . '</contact:id><contact:crDate>' . self::iso(time()) . '</contact:crDate></contact:creData>');
        }
        if (!isset($this->contacts[$id])) {
            throw new EppFault(2303, '#20004 - contact object not found using search term');
        }
        $c = $this->contacts[$id];
        if ($verb === 'info') {
            $street = '';
            foreach ($c['street'] ?? [] as $s) {
                $street .= '<contact:street>' . self::esc($s) . '</contact:street>';
            }
            $own = $c['clID'] === $this->clid;
            $res = '<contact:infData xmlns:contact="' . $C . '"><contact:id>' . self::esc($id) . '</contact:id><contact:roid>C' . crc32($id) . '-IN</contact:roid><contact:status s="ok"/>'
                . '<contact:postalInfo type="int"><contact:name>' . self::esc($c['name']) . '</contact:name>' . (($c['org'] ?? '') !== '' ? '<contact:org>' . self::esc($c['org']) . '</contact:org>' : '')
                . '<contact:addr>' . $street . '<contact:city>' . self::esc($c['city'] ?? 'Delhi') . '</contact:city>'
                . (($c['sp'] ?? '') !== '' ? '<contact:sp>' . self::esc($c['sp']) . '</contact:sp>' : '') . (($c['pc'] ?? '') !== '' ? '<contact:pc>' . self::esc($c['pc']) . '</contact:pc>' : '')
                . '<contact:cc>' . self::esc($c['cc']) . '</contact:cc></contact:addr></contact:postalInfo>'
                . '<contact:voice>' . self::esc($c['voice']) . '</contact:voice>' . (($c['fax'] ?? '') !== '' ? '<contact:fax>' . self::esc($c['fax']) . '</contact:fax>' : '')
                . '<contact:email>' . self::esc($c['email']) . '</contact:email><contact:clID>' . self::esc($c['clID']) . '</contact:clID><contact:crID>' . self::esc($c['clID']) . '</contact:crID>'
                . '<contact:crDate>' . self::iso($c['crDate']) . '</contact:crDate>'
                . ($own ? '<contact:authInfo><contact:pw>' . self::esc($c['authInfo']) . '</contact:pw></contact:authInfo>' : '') . '</contact:infData>';
            return self::response(1000, $clTRID, $res);
        }
        if ($c['clID'] !== $this->clid) {
            throw new EppFault(2201, 'Authorization error');
        }
        if ($verb === 'update') {
            foreach (['voice', 'fax', 'email'] as $f) {
                if ($x->query("contact:chg/contact:$f", $obj)->length > 0) {
                    $c[$f] = self::text($x, "contact:chg/contact:$f", $obj);
                }
            }
            $name = self::text($x, 'contact:chg/contact:postalInfo/contact:name', $obj);
            if ($name !== '') {
                $c['name'] = $name;
            }
            if ($x->query('contact:chg/contact:postalInfo/contact:addr', $obj)->length > 0) {
                $c['street'] = self::texts($x, 'contact:chg/contact:postalInfo/contact:addr/contact:street', $obj);
                $c['city'] = self::text($x, 'contact:chg/contact:postalInfo/contact:addr/contact:city', $obj);
                $c['cc'] = self::text($x, 'contact:chg/contact:postalInfo/contact:addr/contact:cc', $obj);
            }
            $this->contacts[$id] = $c;
            return self::response(1000, $clTRID);
        }
        if ($verb === 'delete') {
            foreach ($this->domains as $d) {
                if ($d['registrant'] === $id || in_array($id, array_merge([], ...array_values($d['contacts'])), true)) {
                    throw new EppFault(2305, "object $id is still in use");
                }
            }
            unset($this->contacts[$id]);
            return self::response(1000, $clTRID);
        }
        return self::response(2101, $clTRID);
    }

    private function host(string $verb, \DOMElement $obj, \DOMXPath $x, ?string $clTRID): string
    {
        $H = self::NS_HOST;
        $name = strtolower(self::text($x, 'host:name', $obj));
        if ($verb === 'check') {
            $cd = '';
            foreach (self::texts($x, 'host:name', $obj) as $n) {
                $n = strtolower($n);
                $cd .= '<host:cd><host:name avail="' . (isset($this->hosts[$n]) ? '0' : '1') . '">' . self::esc($n) . '</host:name></host:cd>';
            }
            return self::response(1000, $clTRID, '<host:chkData xmlns:host="' . $H . '">' . $cd . '</host:chkData>');
        }
        if ($verb === 'create') {
            if (isset($this->hosts[$name])) {
                throw new EppFault(2302, 'non-unique host name');
            }
            $addrs = self::texts($x, 'host:addr', $obj);
            if ($addrs === [] && preg_match('/\.(in|xn--h2brj9c)$/', $name)) {
                throw new EppFault(2308, "host $name requires glue");
            }
            foreach ($addrs as $a) {
                if (str_starts_with($a, '192.0.2.')) {
                    throw new EppFault(2306, "address $a forbidden by rule for 192.0.2.0/24, Reserved for TEST-NET-1 RFC5737");
                }
            }
            $this->hosts[$name] = ['name' => $name, 'addrs' => $addrs, 'clID' => $this->clid, 'crDate' => time()];
            return self::response(1000, $clTRID, '<host:creData xmlns:host="' . $H . '"><host:name>' . self::esc($name) . '</host:name><host:crDate>' . self::iso(time()) . '</host:crDate></host:creData>');
        }
        if (!isset($this->hosts[$name])) {
            throw new EppFault(2303, '#20014 - host object not found using search term');
        }
        $h = $this->hosts[$name];
        if ($verb === 'info') {
            $addr = '';
            foreach ($h['addrs'] as $a) {
                $addr .= '<host:addr ip="' . (str_contains($a, ':') ? 'v6' : 'v4') . '">' . self::esc($a) . '</host:addr>';
            }
            return self::response(1000, $clTRID, '<host:infData xmlns:host="' . $H . '"><host:name>' . self::esc($name) . '</host:name><host:roid>H' . crc32($name) . '-IN</host:roid><host:status s="ok"/>' . $addr
                . '<host:clID>' . self::esc($h['clID']) . '</host:clID><host:crID>' . self::esc($h['clID']) . '</host:crID><host:crDate>' . self::iso($h['crDate']) . '</host:crDate></host:infData>');
        }
        if ($h['clID'] !== $this->clid) {
            throw new EppFault(2201, 'Authorization error');
        }
        if ($verb === 'update') {
            $h['addrs'] = array_values(array_diff($h['addrs'], self::texts($x, 'host:rem/host:addr', $obj)));
            $h['addrs'] = array_values(array_unique([...$h['addrs'], ...self::texts($x, 'host:add/host:addr', $obj)]));
            $new = strtolower(self::text($x, 'host:chg/host:name', $obj));
            unset($this->hosts[$name]);
            $h['name'] = $new !== '' ? $new : $name;
            $this->hosts[$h['name']] = $h;
            return self::response(1000, $clTRID);
        }
        if ($verb === 'delete') {
            foreach ($this->domains as $d) {
                if (in_array($name, $d['ns'], true)) {
                    throw new EppFault(2305, 'Object association prohibits operation: host in use');
                }
            }
            unset($this->hosts[$name]);
            return self::response(1000, $clTRID);
        }
        return self::response(2101, $clTRID);
    }
}

/** An EPP error answer of the fake registry. */
final class EppFault extends \RuntimeException
{
    public function __construct(public readonly int $eppCode, string $message = '', public readonly string $extra = '')
    {
        parent::__construct($message);
    }
}
