<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Command;

use AllsWeb\NixiEpp\Internal\Dates;
use AllsWeb\NixiEpp\Internal\Parse;
use AllsWeb\NixiEpp\Internal\Response;
use AllsWeb\NixiEpp\Internal\Session;
use AllsWeb\NixiEpp\Internal\Validate;
use AllsWeb\NixiEpp\Internal\Xml;
use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\NixiEppException;
use AllsWeb\NixiEpp\Result\AuthCodeResetResult;
use AllsWeb\NixiEpp\Result\AuthCodeResult;
use AllsWeb\NixiEpp\Result\DomainActionResult;
use AllsWeb\NixiEpp\Result\DomainCheckResult;
use AllsWeb\NixiEpp\Result\DomainCreateResult;
use AllsWeb\NixiEpp\Result\DomainInfo;
use AllsWeb\NixiEpp\Result\DomainRenewResult;
use AllsWeb\NixiEpp\Result\DsData;
use AllsWeb\NixiEpp\Result\RestoreResult;
use AllsWeb\NixiEpp\Result\Result;
use AllsWeb\NixiEpp\Result\SetContactsResult;
use AllsWeb\NixiEpp\Result\SetLockResult;
use AllsWeb\NixiEpp\Result\SetNameserversResult;
use AllsWeb\NixiEpp\Result\TransferResult;

/**
 * Domain commands (RFC 5731), with DNSSEC (RFC 5910), restore (RFC 3915) and fees (fee-0.7).
 * Use it as $client->domain.
 */
final class DomainCommands
{
    private const NS = Xml::NS_DOMAIN;
    private const ROLES = ['admin', 'tech', 'billing'];
    /** The statuses a registrar may add or remove (RFC 5731 §2.3). */
    public const CLIENT_STATUSES = ['clientDeleteProhibited', 'clientHold', 'clientRenewProhibited', 'clientTransferProhibited', 'clientUpdateProhibited'];
    /** The status setLock() sets and removes. */
    public const LOCK = 'clientTransferProhibited';
    /** Names per domain:check command; a longer list is sent as several commands. */
    public const CHECK_BATCH = 5;

    /** @internal */
    public function __construct(private readonly Session $session, private readonly HostCommands $hosts)
    {
    }

    private static function open(string $element): string
    {
        return '<domain:' . $element . ' xmlns:domain="' . self::NS . '">';
    }

    private static function name(string $name): string
    {
        return Xml::el('domain:name', $name);
    }

    private static function action(Response $res, string $name): DomainActionResult
    {
        return new DomainActionResult($res->result(), $name, Validate::unicode($name));
    }

    /**
     * Which names are free to register. Names are sent five per command; the result lists them
     * in the order asked, and leaves out a name the registry did not answer.
     *
     * @param list<string> $names for example ['example.in', 'example.co.in']
     * @param array{fee?: array{command: string, years?: int, currency?: string}} $options
     *        fee: also ask the price (fee-0.7) of create, renew, transfer or restore
     */
    public function check(array $names, array $options = []): DomainCheckResult
    {
        $names = Validate::domainNames($names);
        Validate::keys($options, ['fee'], 'options');
        $ext = '';
        if (isset($options['fee'])) {
            $fee = $options['fee'];
            if (!is_array($fee)) {
                throw NixiEppException::validation('options.fee must be an array: [\'command\' => \'create\', \'years\' => 1]');
            }
            Validate::keys($fee, ['command', 'years', 'currency'], 'options.fee');
            $command = Validate::oneOf($fee['command'] ?? null, ['create', 'renew', 'transfer', 'restore'], 'options.fee.command');
            $years = Validate::years($fee['years'] ?? 1, 'options.fee.years');
            $currency = isset($fee['currency']) ? Validate::currency($fee['currency'], 'options.fee.currency') : null;
            $this->session->requireExtension(Xml::NS_FEE, 'a fee check');
            $fee = ['command' => $command, 'years' => $years, 'currency' => $currency];
        } else {
            $fee = null;
        }
        $found = [];
        $last = null;
        foreach (array_chunk($names, self::CHECK_BATCH) as $chunk) {
            $ext = '';
            if ($fee !== null) {
                $ext = '<fee:check xmlns:fee="' . Xml::NS_FEE . '">';
                foreach ($chunk as $n) {
                    $ext .= '<fee:domain>' . Xml::el('fee:name', $n) . ($fee['currency'] !== null ? Xml::el('fee:currency', $fee['currency']) : '')
                        . Xml::el('fee:command', $fee['command']) . Xml::el('fee:period', $fee['years'], ' unit="y"') . '</fee:domain>';
                }
                $ext .= '</fee:check>';
            }
            $last = $this->session->run('domain:check', '<check>' . self::open('check') . Xml::each('domain:name', $chunk) . '</domain:check></check>', $ext);
            $fees = $fee !== null ? Parse::feeInfos($last->ext(Xml::NS_FEE, 'chkData')) : [];
            foreach (Parse::checkItems($last->data(self::NS, 'chkData'), self::NS, $fees) as $item) {
                $found[$item->name] = $item;
            }
        }
        $items = [];
        foreach ($names as $n) {
            if (isset($found[$n])) {
                $items[] = $found[$n];
            }
        }
        return new DomainCheckResult($last === null ? new Result(1000, '', null, null) : $last->result(), $items);
    }

    /**
     * Everything the registry holds about a domain.
     *
     * @param array{authInfo?: string, hosts?: string} $options
     *        authInfo: the auth code, to see a domain another registrar sponsors;
     *        hosts: all (default), del, sub or none
     */
    public function info(string $name, #[\SensitiveParameter] array $options = []): DomainInfo
    {
        $name = Validate::domainName($name);
        Validate::keys($options, ['authInfo', 'hosts'], 'options');
        $hosts = Validate::oneOf($options['hosts'] ?? 'all', ['all', 'del', 'sub', 'none'], 'options.hosts');
        $secrets = [];
        $auth = '';
        if (isset($options['authInfo'])) {
            $code = Validate::authCode($options['authInfo'], 'options.authInfo');
            $secrets[] = $code;
            $auth = '<domain:authInfo>' . Xml::el('domain:pw', $code) . '</domain:authInfo>';
        }
        $res = $this->session->run('domain:info', '<info>' . self::open('info') . Xml::el('domain:name', $name, ' hosts="' . $hosts . '"') . $auth . '</domain:info></info>', '', $secrets);
        $d = $res->data(self::NS, 'infData');
        $contacts = [];
        $contactList = [];
        foreach (Xml::children($d, self::NS, 'contact') as $c) {
            $type = Xml::attr($c, 'type');
            $id = trim($c->textContent);
            if (in_array($type, self::ROLES, true) && $id !== '') {
                $contacts[$type] ??= $id;
                $contactList[] = ['type' => $type, 'id' => $id];
            }
        }
        $ns = [];
        $nsEl = Xml::child($d, self::NS, 'ns');
        foreach (Xml::texts($nsEl, self::NS, 'hostObj') as $h) {
            $ns[] = strtolower($h);
        }
        foreach (Xml::children($nsEl, self::NS, 'hostAttr') as $ha) {
            $h = Xml::text($ha, self::NS, 'hostName');
            if ($h !== null && $h !== '') {
                $ns[] = strtolower($h);
            }
        }
        $ds = [];
        foreach (Xml::children($res->ext(Xml::NS_SECDNS, 'infData'), Xml::NS_SECDNS, 'dsData') as $el) {
            $ds[] = new DsData(
                (int) Xml::text($el, Xml::NS_SECDNS, 'keyTag'),
                (int) Xml::text($el, Xml::NS_SECDNS, 'alg'),
                (int) Xml::text($el, Xml::NS_SECDNS, 'digestType'),
                strtoupper((string) Xml::text($el, Xml::NS_SECDNS, 'digest')),
            );
        }
        $dates = [];
        foreach (['crDate', 'upDate', 'exDate', 'trDate'] as $k) {
            $dates[$k] = Dates::iso(Xml::text($d, self::NS, $k));
        }
        $clID = Xml::text($d, self::NS, 'clID');
        $pw = Xml::text(Xml::child($d, self::NS, 'authInfo'), self::NS, 'pw');
        $infoName = Parse::echoedName(Xml::text($d, self::NS, 'name'), $name);
        $idnData = $res->ext(Xml::NS_IDN, 'data');
        $table = Xml::text($idnData, Xml::NS_IDN, 'table');
        return new DomainInfo(
            $res->result(),
            $infoName,
            Validate::unicode($infoName),
            $table === '' ? null : $table,
            Xml::text($d, self::NS, 'roid'),
            Parse::statuses($d, self::NS),
            Parse::statuses($res->ext(Xml::NS_RGP, 'infData'), Xml::NS_RGP, 'rgpStatus'),
            Xml::text($d, self::NS, 'registrant'),
            $contacts,
            $contactList,
            array_values(array_unique($ns)),
            array_map('strtolower', Xml::texts($d, self::NS, 'host')),
            $clID,
            $clID !== null && strcasecmp($clID, $this->session->clientId()) === 0,
            Xml::text($d, self::NS, 'crID'),
            Xml::text($d, self::NS, 'upID'),
            $dates['crDate'],
            $dates['upDate'],
            $dates['exDate'],
            $dates['trDate'],
            Parse::dates($dates),
            $pw === '' ? null : $pw,
            $ds,
        );
    }

    /**
     * Contact ids by role; each role takes one id or a list of ids.
     *
     * @return array<string, list<string>>
     */
    private static function roles(mixed $contacts, string $field): array
    {
        if (!is_array($contacts)) {
            throw NixiEppException::validation("$field must be an array by role: ['admin' => 'ID', 'tech' => 'ID', 'billing' => 'ID']");
        }
        Validate::keys($contacts, self::ROLES, $field);
        $out = [];
        foreach (self::ROLES as $role) {
            if (!isset($contacts[$role])) {
                continue;
            }
            $ids = is_array($contacts[$role]) ? $contacts[$role] : [$contacts[$role]];
            if (!array_is_list($ids) || $ids === []) {
                throw NixiEppException::validation("$field.$role must be a contact id or a non-empty list of contact ids");
            }
            $out[$role] = Validate::contactIds($ids, "$field.$role");
        }
        return $out;
    }

    /**
     * A list of ['type' => role, 'id' => contact id] to XML.
     */
    private static function contactList(mixed $list, string $field): string
    {
        if (!is_array($list) || !array_is_list($list)) {
            throw NixiEppException::validation("$field must be a list of ['type' => 'admin|tech|billing', 'id' => 'ID']");
        }
        $xml = '';
        foreach ($list as $i => $c) {
            if (!is_array($c)) {
                throw NixiEppException::validation("{$field}[$i] must be ['type' => 'admin|tech|billing', 'id' => 'ID']");
            }
            Validate::keys($c, ['type', 'id'], "{$field}[$i]");
            $type = Validate::oneOf($c['type'] ?? null, self::ROLES, "{$field}[$i].type");
            $xml .= Xml::el('domain:contact', Validate::contactId($c['id'] ?? null, "{$field}[$i].id"), ' type="' . $type . '"');
        }
        return $xml;
    }

    /**
     * @param array<mixed> $options
     * @return array{currency: ?string, amount: string}|null
     */
    private function fee(array $options, string $what): ?array
    {
        if (!isset($options['fee'])) {
            return null;
        }
        $fee = $options['fee'];
        if (!is_array($fee)) {
            throw NixiEppException::validation('fee must be an array: [\'amount\' => \'20.00\', \'currency\' => \'USD\']');
        }
        Validate::keys($fee, ['amount', 'currency'], 'fee');
        $out = [
            'currency' => isset($fee['currency']) ? Validate::currency($fee['currency'], 'fee.currency') : null,
            'amount' => Validate::amount($fee['amount'] ?? null, 'fee.amount'),
        ];
        $this->session->requireExtension(Xml::NS_FEE, "$what with a fee");
        return $out;
    }

    /** @param ?array{currency: ?string, amount: string} $fee */
    private static function feeXml(string $element, ?array $fee): string
    {
        if ($fee === null) {
            return '';
        }
        return '<fee:' . $element . ' xmlns:fee="' . Xml::NS_FEE . '">'
            . ($fee['currency'] !== null ? Xml::el('fee:currency', $fee['currency']) : '')
            . Xml::el('fee:fee', $fee['amount']) . '</fee:' . $element . '>';
    }

    /** @param list<array{keyTag: int, alg: int, digestType: int, digest: string}> $list */
    private static function dsXml(array $list): string
    {
        $xml = '';
        foreach ($list as $ds) {
            $xml .= '<secDNS:dsData>' . Xml::el('secDNS:keyTag', $ds['keyTag']) . Xml::el('secDNS:alg', $ds['alg'])
                . Xml::el('secDNS:digestType', $ds['digestType']) . Xml::el('secDNS:digest', $ds['digest']) . '</secDNS:dsData>';
        }
        return $xml;
    }

    /**
     * Registers a domain.
     *
     * @param array{name: string, years?: int, registrant: string, contacts: array{admin?: string|list<string>, tech?: string|list<string>, billing?: string|list<string>},
     *   nameservers?: list<string>, authInfo?: string, dsData?: list<array{keyTag: int, alg: int, digestType: int, digest: string}>,
     *   fee?: array{amount: string, currency?: string}, idnTable?: string} $input
     *        years defaults to 1; authInfo is generated when not given and returned in the result: store it;
     *        idnTable: for an internationalised name, the registry's IDN table (idn-1.0), sent with its Unicode form
     */
    public function create(#[\SensitiveParameter] array $input): DomainCreateResult
    {
        Validate::keys($input, ['name', 'years', 'registrant', 'contacts', 'nameservers', 'authInfo', 'dsData', 'fee', 'idnTable'], 'input');
        $name = Validate::domainName($input['name'] ?? null, 'name');
        $idn = '';
        if (isset($input['idnTable'])) {
            $table = is_string($input['idnTable']) ? trim($input['idnTable']) : '';
            if (!preg_match('/^[\x21-\x7E]{1,64}$/', $table)) {
                throw NixiEppException::validation('idnTable must be the name of an IDN table the registry offers, for example "hi"');
            }
            if (!str_contains($name, 'xn--')) {
                throw NixiEppException::validation('idnTable is only for an internationalised name (one with an xn-- label)');
            }
            $this->session->requireExtension(Xml::NS_IDN, 'an IDN table');
            $idn = '<idn:data xmlns:idn="' . Xml::NS_IDN . '">' . Xml::el('idn:table', $table) . Xml::el('idn:uname', Validate::unicode($name)) . '</idn:data>';
        }
        $years = Validate::years($input['years'] ?? 1);
        $registrant = Validate::contactId($input['registrant'] ?? null, 'registrant');
        if (!isset($input['contacts'])) {
            throw NixiEppException::validation('contacts is required: [\'admin\' => \'ID\', \'tech\' => \'ID\', \'billing\' => \'ID\']');
        }
        $contacts = self::roles($input['contacts'], 'contacts');
        $ns = isset($input['nameservers']) ? Validate::hostNames($input['nameservers'], 'nameservers', true) : [];
        $authInfo = isset($input['authInfo']) ? Validate::authCode($input['authInfo']) : NixiEppClient::generateAuthCode();
        $ds = isset($input['dsData']) ? Validate::dsList($input['dsData'], 'dsData') : [];
        $fee = $this->fee($input, 'domain create');
        if ($ds !== []) {
            $this->session->requireExtension(Xml::NS_SECDNS, 'DS records');
        }
        $contactXml = '';
        foreach ($contacts as $role => $ids) {
            foreach ($ids as $id) {
                $contactXml .= Xml::el('domain:contact', $id, ' type="' . $role . '"');
            }
        }
        $inner = '<create>' . self::open('create') . self::name($name) . Xml::el('domain:period', $years, ' unit="y"')
            . ($ns !== [] ? '<domain:ns>' . Xml::each('domain:hostObj', $ns) . '</domain:ns>' : '')
            . Xml::el('domain:registrant', $registrant) . $contactXml
            . '<domain:authInfo>' . Xml::el('domain:pw', $authInfo) . '</domain:authInfo></domain:create></create>';
        $ext = ($ds !== [] ? '<secDNS:create xmlns:secDNS="' . Xml::NS_SECDNS . '">' . self::dsXml($ds) . '</secDNS:create>' : '')
            . $idn . self::feeXml('create', $fee);
        try {
            $res = $this->session->run('domain:create', $inner, $ext, [$authInfo]);
        } catch (NixiEppException $e) {
            throw self::idnHint($e, $name);
        }
        $d = $res->data(self::NS, 'creData');
        $crDate = Dates::iso(Xml::text($d, self::NS, 'crDate'));
        $exDate = Dates::iso(Xml::text($d, self::NS, 'exDate'));
        $created = Parse::echoedName(Xml::text($d, self::NS, 'name'), $name);
        return new DomainCreateResult(
            $res->result(),
            $created,
            Validate::unicode($created),
            $crDate,
            $exDate,
            Parse::dates(['crDate' => $crDate, 'exDate' => $exDate]),
            $authInfo,
            Parse::feeCharged($res, 'creData'),
        );
    }

    /**
     * Renews a domain. curExpDate is the current expiry day the registry holds
     * (DomainInfo::$date->exDate): the registry refuses a renew whose curExpDate is not that day
     * (EPP 2004 "Parameter value range error" on the .IN Registry, measured on OT&E), which also
     * stops a retried renew from charging twice.
     *
     * @param string $curExpDate YYYY-MM-DD (an ISO 8601 date-time is accepted; its UTC day is used)
     * @param array{fee?: array{amount: string, currency?: string}} $options
     */
    public function renew(string $name, string $curExpDate, int $years, array $options = []): DomainRenewResult
    {
        $name = Validate::domainName($name);
        $cur = Validate::date($curExpDate, 'curExpDate');
        $years = Validate::years($years);
        Validate::keys($options, ['fee'], 'options');
        $fee = $this->fee($options, 'domain renew');
        $inner = '<renew>' . self::open('renew') . self::name($name) . Xml::el('domain:curExpDate', $cur)
            . Xml::el('domain:period', $years, ' unit="y"') . '</domain:renew></renew>';
        $res = $this->session->run('domain:renew', $inner, self::feeXml('renew', $fee));
        $d = $res->data(self::NS, 'renData');
        $exDate = Dates::iso(Xml::text($d, self::NS, 'exDate'));
        $renewed = Parse::echoedName(Xml::text($d, self::NS, 'name'), $name);
        return new DomainRenewResult($res->result(), $renewed, Validate::unicode($renewed), $exDate, Parse::dates(['exDate' => $exDate]), Parse::feeCharged($res, 'renData'));
    }

    /**
     * Changes a domain. The registry applies removals first, then changes, then additions.
     *
     * @param array{add?: array<string, mixed>, rem?: array<string, mixed>, chg?: array<string, mixed>} $changes
     *        add / rem: nameservers (list), contacts (list of ['type' => role, 'id' => id]),
     *        statuses (client* only), dsData (list; rem also takes 'all');
     *        chg: registrant (contact id), authInfo (new auth code)
     */
    public function update(string $name, #[\SensitiveParameter] array $changes): DomainActionResult
    {
        $name = Validate::domainName($name);
        Validate::keys($changes, ['add', 'rem', 'chg'], 'changes');
        $parts = [];
        $secDns = ['add' => '', 'rem' => ''];
        foreach (['add', 'rem'] as $op) {
            if (!isset($changes[$op])) {
                continue;
            }
            $c = $changes[$op];
            if (!is_array($c)) {
                throw NixiEppException::validation("changes.$op must be an array");
            }
            Validate::keys($c, ['nameservers', 'contacts', 'statuses', 'dsData'], "changes.$op");
            $ns = isset($c['nameservers']) ? Validate::hostNames($c['nameservers'], "changes.$op.nameservers", true) : [];
            $xml = ($ns !== [] ? '<domain:ns>' . Xml::each('domain:hostObj', $ns) . '</domain:ns>' : '')
                . (isset($c['contacts']) ? self::contactList($c['contacts'], "changes.$op.contacts") : '');
            foreach (isset($c['statuses']) ? Validate::statuses($c['statuses'], "changes.$op.statuses", self::CLIENT_STATUSES) : [] as $s) {
                $xml .= '<domain:status s="' . Xml::esc($s) . '"/>';
            }
            if ($xml !== '') {
                $parts[$op] = '<domain:' . $op . '>' . $xml . '</domain:' . $op . '>';
            }
            if (isset($c['dsData'])) {
                $this->session->requireExtension(Xml::NS_SECDNS, 'DS records');
                $secDns[$op] = $op === 'rem' && $c['dsData'] === 'all'
                    ? '<secDNS:rem><secDNS:all>true</secDNS:all></secDNS:rem>'
                    : '<secDNS:' . $op . '>' . self::dsXml(Validate::dsList($c['dsData'], "changes.$op.dsData")) . '</secDNS:' . $op . '>';
            }
        }
        $secrets = [];
        if (isset($changes['chg'])) {
            $c = $changes['chg'];
            if (!is_array($c)) {
                throw NixiEppException::validation('changes.chg must be an array');
            }
            Validate::keys($c, ['registrant', 'authInfo'], 'changes.chg');
            $xml = isset($c['registrant']) ? Xml::el('domain:registrant', Validate::contactId($c['registrant'], 'changes.chg.registrant')) : '';
            if (isset($c['authInfo'])) {
                $code = Validate::authCode($c['authInfo'], 'changes.chg.authInfo');
                $secrets[] = $code;
                $xml .= '<domain:authInfo>' . Xml::el('domain:pw', $code) . '</domain:authInfo>';
            }
            if ($xml !== '') {
                $parts['chg'] = '<domain:chg>' . $xml . '</domain:chg>';
            }
        }
        if ($parts === [] && $secDns['add'] === '' && $secDns['rem'] === '') {
            throw NixiEppException::validation('changes holds nothing to change');
        }
        $inner = '<update>' . self::open('update') . self::name($name) . ($parts['add'] ?? '') . ($parts['rem'] ?? '') . ($parts['chg'] ?? '') . '</domain:update></update>';
        // secDNS-1.1 wants rem before add.
        $ext = $secDns['add'] !== '' || $secDns['rem'] !== ''
            ? '<secDNS:update xmlns:secDNS="' . Xml::NS_SECDNS . '">' . $secDns['rem'] . $secDns['add'] . '</secDNS:update>'
            : '';
        return self::action($this->session->run('domain:update', $inner, $ext, $secrets), $name);
    }

    /** Deletes a domain. It enters the redemption grace period, from which restore() can bring it back. */
    public function delete(string $name): DomainActionResult
    {
        $name = Validate::domainName($name);
        return self::action($this->session->run('domain:delete', '<delete>' . self::open('delete') . self::name($name) . '</domain:delete></delete>'), $name);
    }

    private function transfer(string $op, string $name, ?string $authInfo, ?int $years, string $ext = ''): TransferResult
    {
        $inner = '<transfer op="' . $op . '">' . self::open('transfer') . self::name($name)
            . ($years !== null ? Xml::el('domain:period', $years, ' unit="y"') : '')
            . ($authInfo !== null ? '<domain:authInfo>' . Xml::el('domain:pw', $authInfo) . '</domain:authInfo>' : '')
            . '</domain:transfer></transfer>';
        $res = $this->session->run('domain:transfer:' . $op, $inner, $ext, $authInfo !== null ? [$authInfo] : []);
        $t = Parse::transferData($res->data(self::NS, 'trnData'), $name);
        return new TransferResult($res->result(), $t->name, Validate::unicode($t->name), $t->trStatus, $t->reID, $t->reDate, $t->acID, $t->acDate, $t->exDate, $t->date, Parse::feeCharged($res, 'trnData'));
    }

    /**
     * Asks to transfer a domain to you.
     *
     * @param array{authInfo: string, years?: int, fee?: array{amount: string, currency?: string}} $options
     *        authInfo: the domain's auth code from its owner; years: added on transfer, when the registry allows it
     */
    public function transferRequest(string $name, #[\SensitiveParameter] array $options): TransferResult
    {
        $name = Validate::domainName($name);
        Validate::keys($options, ['authInfo', 'years', 'fee'], 'options');
        $code = Validate::authCode($options['authInfo'] ?? null, 'options.authInfo');
        $years = isset($options['years']) ? Validate::years($options['years'], 'options.years') : null;
        $fee = $this->fee($options, 'domain transfer');
        return $this->transfer('request', $name, $code, $years, self::feeXml('transfer', $fee));
    }

    /**
     * The state of a pending (or the last) transfer.
     *
     * @param array{authInfo?: string} $options authInfo: needed when you are not a party to the transfer
     */
    public function transferQuery(string $name, #[\SensitiveParameter] array $options = []): TransferResult
    {
        $name = Validate::domainName($name);
        Validate::keys($options, ['authInfo'], 'options');
        return $this->transfer('query', $name, isset($options['authInfo']) ? Validate::authCode($options['authInfo'], 'options.authInfo') : null, null);
    }

    /** As the losing registrar: let the transfer go ahead now. */
    public function transferApprove(string $name): TransferResult
    {
        return $this->transfer('approve', Validate::domainName($name), null, null);
    }

    /** As the losing registrar: refuse the transfer. */
    public function transferReject(string $name): TransferResult
    {
        return $this->transfer('reject', Validate::domainName($name), null, null);
    }

    /** As the gaining registrar: withdraw your transfer request. */
    public function transferCancel(string $name): TransferResult
    {
        return $this->transfer('cancel', Validate::domainName($name), null, null);
    }

    /**
     * Restores a deleted domain in its redemption grace period (the RGP restore request,
     * RFC 3915). The registry may then want a restore report: see restoreReport().
     *
     * @param array{fee?: array{amount: string, currency?: string}} $options
     */
    public function restore(string $name, array $options = []): RestoreResult
    {
        $name = Validate::domainName($name);
        Validate::keys($options, ['fee'], 'options');
        $fee = $this->fee($options, 'domain restore');
        $this->session->requireExtension(Xml::NS_RGP, 'restore');
        $ext = '<rgp:update xmlns:rgp="' . Xml::NS_RGP . '"><rgp:restore op="request"/></rgp:update>' . self::feeXml('update', $fee);
        $res = $this->session->run('domain:restore', '<update>' . self::open('update') . self::name($name) . '<domain:chg/></domain:update></update>', $ext);
        return new RestoreResult($res->result(), $name, Validate::unicode($name), Parse::statuses($res->ext(Xml::NS_RGP, 'upData'), Xml::NS_RGP, 'rgpStatus'), Parse::feeCharged($res, 'updData'));
    }

    /**
     * Sends the RGP restore report that completes a restore (RFC 3915 §4.2.5). Write it in English.
     *
     * @param array{preData: string, postData: string, delTime: string, resTime: string, resReason: string,
     *   statements: list<string>, other?: string} $report delTime and resTime are ISO 8601 date-times;
     *   statements are one or two sentences, for example that the information is true
     * @param array{fee?: array{amount: string, currency?: string}} $options
     */
    public function restoreReport(string $name, array $report, array $options = []): DomainActionResult
    {
        $name = Validate::domainName($name);
        Validate::keys($report, ['preData', 'postData', 'delTime', 'resTime', 'resReason', 'statements', 'other'], 'report');
        Validate::keys($options, ['fee'], 'options');
        $statements = $report['statements'] ?? null;
        if (!is_array($statements) || !array_is_list($statements) || count($statements) < 1 || count($statements) > 2) {
            throw NixiEppException::validation('report.statements must be a list of one or two statements');
        }
        $xml = Xml::el('rgp:preData', Validate::text($report['preData'] ?? null, 'report.preData', 10000))
            . Xml::el('rgp:postData', Validate::text($report['postData'] ?? null, 'report.postData', 10000))
            . Xml::el('rgp:delTime', Validate::dateTime($report['delTime'] ?? null, 'report.delTime'))
            . Xml::el('rgp:resTime', Validate::dateTime($report['resTime'] ?? null, 'report.resTime'))
            . Xml::el('rgp:resReason', Validate::text($report['resReason'] ?? null, 'report.resReason'));
        foreach ($statements as $i => $s) {
            $xml .= Xml::el('rgp:statement', Validate::text($s, "report.statements[$i]"));
        }
        if (isset($report['other'])) {
            $xml .= Xml::el('rgp:other', Validate::text($report['other'], 'report.other', 10000));
        }
        $fee = $this->fee($options, 'domain restore report');
        $this->session->requireExtension(Xml::NS_RGP, 'restoreReport');
        $ext = '<rgp:update xmlns:rgp="' . Xml::NS_RGP . '"><rgp:restore op="report"><rgp:report>' . $xml . '</rgp:report></rgp:restore></rgp:update>'
            . self::feeXml('update', $fee);
        return self::action($this->session->run('domain:restore:report', '<update>' . self::open('update') . self::name($name) . '<domain:chg/></domain:update></update>', $ext), $name);
    }

    // ── Helpers: several commands for one common task ────────────────────────────────────────

    /**
     * Sets the domain's name servers to exactly this list: adds the missing ones, removes the
     * others, and first creates host objects that do not exist yet.
     *
     * @param list<string|array{name: string, addrs?: list<string>}> $nameservers
     *        a host below a .in domain (ns1.example.in) needs its glue addresses: pass ['name' => ..., 'addrs' => [...]]
     */
    public function setNameservers(string $name, array $nameservers): SetNameserversResult
    {
        $name = Validate::domainName($name);
        if (!array_is_list($nameservers) || $nameservers === []) {
            throw NixiEppException::validation('nameservers must be a non-empty list');
        }
        $wanted = [];
        $addrs = [];
        foreach ($nameservers as $i => $ns) {
            if (is_array($ns)) {
                Validate::keys($ns, ['name', 'addrs'], "nameservers[$i]");
                $host = Validate::hostName($ns['name'] ?? null, "nameservers[$i].name");
                $addrs[$host] = Validate::hostAddresses($ns['addrs'] ?? [], "nameservers[$i].addrs", $this->session->documentationAddressesAllowed());
            } else {
                $host = Validate::hostName($ns, "nameservers[$i]");
            }
            $wanted[] = $host;
        }
        $wanted = array_values(array_unique($wanted));
        if (count($wanted) > 13) {
            throw NixiEppException::validation('nameservers takes at most 13 names');
        }
        // hosts="del": the name servers. With "none" the registry leaves them out (RFC 5731), and
        // every wanted name would look new (OT&E: 2302 "#31016 - domain - host association already exists").
        $info = $this->info($name, ['hosts' => 'del']);
        $have = [];
        foreach ($info->nameservers as $h) {
            $have[self::hostKey($h)] = $h;
        }
        $want = [];
        foreach ($wanted as $h) {
            $want[self::hostKey($h)] = $h;
        }
        $added = array_values(array_diff_key($want, $have));
        $removed = array_values(array_diff_key($have, $want));
        if ($added === [] && $removed === []) {
            return new SetNameserversResult($info, $name, Validate::unicode($name), [], [], []);
        }
        $created = $added !== [] ? $this->hosts->ensureWith($added, $addrs)->created : [];
        $changes = [];
        if ($added !== []) {
            $changes['add'] = ['nameservers' => $added];
        }
        if ($removed !== []) {
            $changes['rem'] = ['nameservers' => $removed];
        }
        return new SetNameserversResult($this->update($name, $changes), $name, Validate::unicode($name), $added, $removed, $created);
    }

    /** Where the README says which IDN zones and tables the registry accepts (measured on OT&E). */
    public const IDN_FAQ = 'https://github.com/allswebtech/nixi-epp-php#can-i-register-internationalised-idn-names';

    /**
     * A registry refusal of an internationalised name, with a pointer to the FAQ that lists what
     * OT&E accepted. Nothing is refused locally: the registry may offer a table not measured yet.
     */
    private static function idnHint(NixiEppException $e, string $name): NixiEppException
    {
        $aboutIdn = static fn (string $r): bool => stripos($r, 'idn') !== false;
        if ($e->kind !== NixiEppException::COMMAND || !str_contains($name, 'xn--') || array_filter($e->reasons, $aboutIdn) === []) {
            return $e;
        }
        return new NixiEppException($e->kind, $e->getMessage() . '. Which zones and IDN tables the registry accepts: ' . self::IDN_FAQ, $e->retryable, $e->eppCode, $e->clTRID, $e->svTRID, $e->reasons, $e);
    }

    /** One form per host name for comparing: lower case, no trailing dot, internationalised as A-label. */
    private static function hostKey(string $host): string
    {
        try {
            return Validate::hostName($host);
        } catch (NixiEppException) {
            return strtolower(rtrim(trim($host), '.'));
        }
    }

    /** Locks (true) or unlocks (false) the domain against transfers with clientTransferProhibited. */
    public function setLock(string $name, bool $locked): SetLockResult
    {
        $name = Validate::domainName($name);
        $info = $this->info($name, ['hosts' => 'none']);
        if ($info->hasStatus(self::LOCK) === $locked) {
            return new SetLockResult($info, $name, $locked, false);
        }
        $r = $this->update($name, [$locked ? 'add' : 'rem' => ['statuses' => [self::LOCK]]]);
        return new SetLockResult($r, $name, $locked, true);
    }

    /**
     * Sets the contacts of each role given (registrant, admin, tech, billing) to exactly that set;
     * the roles not given stay as they are. One info, then one update only when something changes.
     *
     * @param array{registrant?: string, admin?: string|list<string>, tech?: string|list<string>, billing?: string|list<string>} $roles
     */
    public function setContacts(string $name, array $roles): SetContactsResult
    {
        $name = Validate::domainName($name);
        Validate::keys($roles, ['registrant', ...self::ROLES], 'roles');
        $registrant = isset($roles['registrant']) ? Validate::contactId($roles['registrant'], 'roles.registrant') : null;
        $rest = $roles;
        unset($rest['registrant']);
        $want = self::roles($rest, 'roles');
        if ($registrant === null && $want === []) {
            throw NixiEppException::validation('roles must name at least one role: registrant, admin, tech or billing');
        }
        $info = $this->info($name, ['hosts' => 'none']);
        $changed = [];
        $add = [];
        $rem = [];
        $chg = [];
        if ($registrant !== null && strcasecmp($registrant, (string) $info->registrant) !== 0) {
            $chg['registrant'] = $registrant;
            $changed[] = 'registrant';
        }
        foreach (self::ROLES as $role) {
            if (!isset($want[$role])) {
                continue;
            }
            $have = [];
            foreach ($info->contactList as $c) {
                if ($c['type'] === $role) {
                    $have[] = $c['id'];
                }
            }
            $toRem = array_values(array_filter($have, static fn (string $id): bool => !self::hasId($want[$role], $id)));
            $toAdd = array_values(array_filter($want[$role], static fn (string $id): bool => !self::hasId($have, $id)));
            if ($toAdd === [] && $toRem === []) {
                continue;
            }
            foreach ($toRem as $id) {
                $rem[] = ['type' => $role, 'id' => $id];
            }
            foreach ($toAdd as $id) {
                $add[] = ['type' => $role, 'id' => $id];
            }
            $changed[] = $role;
        }
        if ($changed === []) {
            return new SetContactsResult($info, $name, []);
        }
        $changes = [];
        if ($add !== []) {
            $changes['add'] = ['contacts' => $add];
        }
        if ($rem !== []) {
            $changes['rem'] = ['contacts' => $rem];
        }
        if ($chg !== []) {
            $changes['chg'] = $chg;
        }
        return new SetContactsResult($this->update($name, $changes), $name, $changed);
    }

    /**
     * Contact ids compare without case, as the registry does.
     *
     * @param list<string> $ids
     */
    private static function hasId(array $ids, string $id): bool
    {
        foreach ($ids as $i) {
            if (strcasecmp($i, $id) === 0) {
                return true;
            }
        }
        return false;
    }

    /** The domain's auth code, as domain info returns it to the sponsoring registrar (null when you do not sponsor it). */
    public function getAuthCode(string $name): AuthCodeResult
    {
        $name = Validate::domainName($name);
        $info = $this->info($name, ['hosts' => 'none']);
        return new AuthCodeResult($info, $name, $info->sponsored ? $info->authInfo : null, $info->sponsored);
    }

    /** Sets a new auth code (a secure random one from generateAuthCode() when none is given) and returns it. */
    public function resetAuthCode(string $name, #[\SensitiveParameter] ?string $authInfo = null): AuthCodeResetResult
    {
        $name = Validate::domainName($name);
        $code = $authInfo === null ? NixiEppClient::generateAuthCode() : Validate::authCode($authInfo);
        $r = $this->update($name, ['chg' => ['authInfo' => $code]]);
        return new AuthCodeResetResult($r, $name, $code);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['session' => $this->session, 'hosts' => $this->hosts];
    }
}
