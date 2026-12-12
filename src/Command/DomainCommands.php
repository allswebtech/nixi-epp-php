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
use AllsWeb\NixiEpp\Result\AuthCodeResult;
use AllsWeb\NixiEpp\Result\CheckResult;
use AllsWeb\NixiEpp\Result\ContactsUpdate;
use AllsWeb\NixiEpp\Result\DomainCreateResult;
use AllsWeb\NixiEpp\Result\DomainInfo;
use AllsWeb\NixiEpp\Result\DomainRenewResult;
use AllsWeb\NixiEpp\Result\DsData;
use AllsWeb\NixiEpp\Result\LockUpdate;
use AllsWeb\NixiEpp\Result\NameserverUpdate;
use AllsWeb\NixiEpp\Result\Result;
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

    /**
     * Which names are free to register.
     *
     * @param list<string> $names for example ['example.in', 'example.co.in']
     * @param array{fee?: array{command?: string, years?: int, currency?: string}} $options
     *        fee: also ask the price (fee-0.7), command create (default), renew, transfer or restore
     */
    public function check(array $names, array $options = []): CheckResult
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
            $command = Validate::oneOf($fee['command'] ?? 'create', ['create', 'renew', 'transfer', 'restore'], 'options.fee.command');
            $years = $command === 'restore' && !isset($fee['years']) ? null : Validate::years($fee['years'] ?? 1, 'options.fee.years');
            $currency = isset($fee['currency']) ? Validate::currency($fee['currency'], 'options.fee.currency') : null;
            $this->session->requireExtension(Xml::NS_FEE, 'a fee check');
            $ext = '<fee:check xmlns:fee="' . Xml::NS_FEE . '">';
            foreach ($names as $n) {
                $ext .= '<fee:domain>' . Xml::el('fee:name', $n) . ($currency !== null ? Xml::el('fee:currency', $currency) : '')
                    . Xml::el('fee:command', $command) . ($years !== null ? Xml::el('fee:period', $years, ' unit="y"') : '') . '</fee:domain>';
            }
            $ext .= '</fee:check>';
        }
        $res = $this->session->run('domain:check', '<check>' . self::open('check') . Xml::each('domain:name', $names) . '</domain:check></check>', $ext);
        $fees = $ext !== '' ? Parse::feeQuotes($res->ext(Xml::NS_FEE, 'chkData')) : [];
        return new CheckResult($res->result(), Parse::checkItems($res->data(self::NS, 'chkData'), self::NS, 'name', $fees));
    }

    /**
     * Everything the registry holds about a domain.
     *
     * @param array{authInfo?: string, hosts?: string} $options
     *        authInfo: the auth code, to see a domain another registrar sponsors;
     *        hosts: all (default), del, sub or none
     */
    public function info(string $name, array $options = []): DomainInfo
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
        return self::parseInfo($res, $name);
    }

    private static function parseInfo(Response $res, string $asked): DomainInfo
    {
        $d = $res->data(self::NS, 'infData');
        $contacts = [];
        foreach (Xml::children($d, self::NS, 'contact') as $c) {
            $type = Xml::attr($c, 'type');
            if (in_array($type, self::ROLES, true)) {
                $contacts[$type][] = trim($c->textContent);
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
        $exDate = Dates::iso(Xml::text($d, self::NS, 'exDate'));
        $pw = Xml::text(Xml::child($d, self::NS, 'authInfo'), self::NS, 'pw');
        return new DomainInfo(
            $res->result(),
            strtolower(Xml::text($d, self::NS, 'name') ?? $asked),
            Xml::text($d, self::NS, 'roid'),
            Parse::statuses($d, self::NS),
            Xml::text($d, self::NS, 'registrant'),
            $contacts,
            array_values(array_unique($ns)),
            array_map('strtolower', Xml::texts($d, self::NS, 'host')),
            Xml::text($d, self::NS, 'clID'),
            Xml::text($d, self::NS, 'crID'),
            Dates::iso(Xml::text($d, self::NS, 'crDate')),
            Xml::text($d, self::NS, 'upID'),
            Dates::iso(Xml::text($d, self::NS, 'upDate')),
            $exDate,
            $exDate === null ? null : substr($exDate, 0, 10),
            Dates::iso(Xml::text($d, self::NS, 'trDate')),
            $pw === '' ? null : $pw,
            $ds,
            self::rgpStatuses($res),
        );
    }

    /** @return list<string> */
    private static function rgpStatuses(Response $res): array
    {
        $out = [];
        foreach (Xml::children($res->ext(Xml::NS_RGP, 'infData'), Xml::NS_RGP, 'rgpStatus') as $s) {
            $v = Xml::attr($s, 's');
            if ($v !== null && $v !== '') {
                $out[] = $v;
            }
        }
        return $out;
    }

    /**
     * Contact roles to XML, in the order the schema wants.
     *
     * @return array{xml: string, map: array<string, list<string>>}
     */
    private static function contacts(mixed $contacts, string $field): array
    {
        if (!is_array($contacts)) {
            throw NixiEppException::validation("$field must be an array by role: ['admin' => 'ID', 'tech' => 'ID', 'billing' => 'ID']");
        }
        Validate::keys($contacts, self::ROLES, $field);
        $xml = '';
        $map = [];
        foreach (self::ROLES as $role) {
            if (!array_key_exists($role, $contacts)) {
                continue;
            }
            $ids = is_array($contacts[$role]) ? $contacts[$role] : [$contacts[$role]];
            foreach (Validate::contactIds(array_values($ids), "$field.$role") as $id) {
                $xml .= Xml::el('domain:contact', $id, ' type="' . $role . '"');
                $map[$role][] = $id;
            }
        }
        return ['xml' => $xml, 'map' => $map];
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
            throw NixiEppException::validation('options.fee must be an array: [\'amount\' => \'20.00\', \'currency\' => \'USD\']');
        }
        Validate::keys($fee, ['amount', 'currency'], 'options.fee');
        $out = [
            'currency' => isset($fee['currency']) ? Validate::currency($fee['currency'], 'options.fee.currency') : null,
            'amount' => Validate::amount($fee['amount'] ?? null, 'options.fee.amount'),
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
     * @param array{name: string, years?: int, registrant: string, contacts?: array<string, string|list<string>>,
     *   nameservers?: list<string>, authInfo?: string, dsData?: list<array{keyTag: int, alg: int, digestType: int, digest: string}>,
     *   fee?: array{amount: string, currency?: string}} $domain
     *        authInfo is generated when not given and returned in the result: store it
     */
    public function create(array $domain): DomainCreateResult
    {
        Validate::keys($domain, ['name', 'years', 'registrant', 'contacts', 'nameservers', 'authInfo', 'dsData', 'fee'], 'domain');
        $name = Validate::domainName($domain['name'] ?? null, 'name');
        $years = Validate::years($domain['years'] ?? 1);
        $registrant = Validate::contactId($domain['registrant'] ?? null, 'registrant');
        $contacts = self::contacts($domain['contacts'] ?? [], 'contacts');
        $ns = isset($domain['nameservers']) ? Validate::hostNames($domain['nameservers'], 'nameservers', true) : [];
        $authInfo = isset($domain['authInfo']) ? Validate::authCode($domain['authInfo']) : NixiEppClient::generateAuthCode();
        $ds = isset($domain['dsData']) ? Validate::dsList($domain['dsData'], 'dsData') : [];
        $fee = $this->fee($domain, 'domain create');
        if ($ds !== []) {
            $this->session->requireExtension(Xml::NS_SECDNS, 'dsData');
        }
        $inner = '<create>' . self::open('create') . self::name($name) . Xml::el('domain:period', $years, ' unit="y"')
            . ($ns !== [] ? '<domain:ns>' . Xml::each('domain:hostObj', $ns) . '</domain:ns>' : '')
            . Xml::el('domain:registrant', $registrant) . $contacts['xml']
            . '<domain:authInfo>' . Xml::el('domain:pw', $authInfo) . '</domain:authInfo></domain:create></create>';
        $ext = ($ds !== [] ? '<secDNS:create xmlns:secDNS="' . Xml::NS_SECDNS . '">' . self::dsXml($ds) . '</secDNS:create>' : '')
            . self::feeXml('create', $fee);
        $res = $this->session->run('domain:create', $inner, $ext, [$authInfo]);
        $d = $res->data(self::NS, 'creData');
        $exDate = Dates::iso(Xml::text($d, self::NS, 'exDate'));
        return new DomainCreateResult(
            $res->result(),
            strtolower(Xml::text($d, self::NS, 'name') ?? $name),
            Dates::iso(Xml::text($d, self::NS, 'crDate')),
            $exDate,
            $exDate === null ? null : substr($exDate, 0, 10),
            $authInfo,
        );
    }

    /**
     * Renews a domain. curExpDate is the current expiry day the registry holds (DomainInfo::$expiryDate):
     * the registry refuses a renew whose curExpDate is not that day (EPP 2306), which also stops a
     * retried renew from charging twice.
     *
     * @param string $curExpDate YYYY-MM-DD (an ISO date-time is accepted; its UTC day is used)
     * @param array{fee?: array{amount: string, currency?: string}} $options
     */
    public function renew(string $name, string $curExpDate, int $years = 1, array $options = []): DomainRenewResult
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
        return new DomainRenewResult($res->result(), strtolower(Xml::text($d, self::NS, 'name') ?? $name), $exDate, $exDate === null ? null : substr($exDate, 0, 10));
    }

    /**
     * Changes a domain. The registry applies removals first, then changes, then additions.
     *
     * @param array{add?: array<string, mixed>, rem?: array<string, mixed>, chg?: array<string, mixed>} $changes
     *        add / rem: nameservers (list), contacts (by role), statuses (client* only), dsData (list; rem also takes 'all');
     *        chg: registrant (contact id), authInfo (new auth code)
     */
    public function update(string $name, array $changes): Result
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
            $ns = isset($c['nameservers']) ? Validate::hostNames($c['nameservers'], "changes.$op.nameservers") : [];
            $contacts = isset($c['contacts']) ? self::contacts($c['contacts'], "changes.$op.contacts")['xml'] : '';
            $statuses = isset($c['statuses']) ? Validate::statuses($c['statuses'], "changes.$op.statuses", self::CLIENT_STATUSES) : [];
            $xml = ($ns !== [] ? '<domain:ns>' . Xml::each('domain:hostObj', $ns) . '</domain:ns>' : '') . $contacts;
            foreach ($statuses as $s) {
                $xml .= '<domain:status s="' . Xml::esc($s) . '"/>';
            }
            if ($xml !== '') {
                $parts[$op] = '<domain:' . $op . '>' . $xml . '</domain:' . $op . '>';
            }
            if (isset($c['dsData'])) {
                $this->session->requireExtension(Xml::NS_SECDNS, 'dsData');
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
        return $this->session->run('domain:update', $inner, $ext, $secrets)->result();
    }

    /** Deletes a domain (it enters the redemption grace period; restore() can bring it back). */
    public function delete(string $name): Result
    {
        $name = Validate::domainName($name);
        return $this->session->run('domain:delete', '<delete>' . self::open('delete') . self::name($name) . '</domain:delete></delete>')->result();
    }

    private function transfer(string $op, string $name, ?string $authInfo, ?int $years, string $ext = ''): TransferResult
    {
        $secrets = $authInfo !== null ? [$authInfo] : [];
        $inner = '<transfer op="' . $op . '">' . self::open('transfer') . self::name($name)
            . ($years !== null ? Xml::el('domain:period', $years, ' unit="y"') : '')
            . ($authInfo !== null ? '<domain:authInfo>' . Xml::el('domain:pw', $authInfo) . '</domain:authInfo>' : '')
            . '</domain:transfer></transfer>';
        $res = $this->session->run('domain:transfer:' . $op, $inner, $ext, $secrets);
        $t = $res->data(self::NS, 'trnData');
        $exDate = Dates::iso(Xml::text($t, self::NS, 'exDate'));
        return new TransferResult(
            $res->result(),
            strtolower(Xml::text($t, self::NS, 'name') ?? $name),
            Xml::text($t, self::NS, 'trStatus'),
            Xml::text($t, self::NS, 'reID'),
            Dates::iso(Xml::text($t, self::NS, 'reDate')),
            Xml::text($t, self::NS, 'acID'),
            Dates::iso(Xml::text($t, self::NS, 'acDate')),
            $exDate,
            $exDate === null ? null : substr($exDate, 0, 10),
        );
    }

    /**
     * Asks to transfer a domain to you with its auth code.
     *
     * @param ?int $years extra years added on transfer, when the registry allows a period
     * @param array{fee?: array{amount: string, currency?: string}} $options
     */
    public function transferRequest(string $name, string $authInfo, ?int $years = null, array $options = []): TransferResult
    {
        $name = Validate::domainName($name);
        $code = Validate::authCode($authInfo);
        $years = $years === null ? null : Validate::years($years);
        Validate::keys($options, ['fee'], 'options');
        $fee = $this->fee($options, 'domain transfer');
        return $this->transfer('request', $name, $code, $years, self::feeXml('transfer', $fee));
    }

    /** The state of a pending (or the last) transfer. */
    public function transferQuery(string $name, ?string $authInfo = null): TransferResult
    {
        return $this->transfer('query', Validate::domainName($name), $authInfo === null ? null : Validate::authCode($authInfo), null);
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
     * Restores a deleted domain in its redemption grace period (RGP request, RFC 3915).
     * Some registries then want a restore report: see restoreReport().
     *
     * @param array{fee?: array{amount: string, currency?: string}} $options
     */
    public function restore(string $name, array $options = []): Result
    {
        $name = Validate::domainName($name);
        Validate::keys($options, ['fee'], 'options');
        $fee = $this->fee($options, 'domain restore');
        $this->session->requireExtension(Xml::NS_RGP, 'restore');
        $ext = '<rgp:update xmlns:rgp="' . Xml::NS_RGP . '"><rgp:restore op="request"/></rgp:update>' . self::feeXml('update', $fee);
        return $this->session->run('domain:restore', '<update>' . self::open('update') . self::name($name) . '<domain:chg/></domain:update></update>', $ext)->result();
    }

    /**
     * Sends the RGP restore report that completes a restore (RFC 3915 §4.2.5). Write it in English.
     *
     * @param array{preData: string, postData: string, delTime: string, resTime: string, resReason: string,
     *   statements: list<string>, other?: string} $report delTime and resTime are ISO 8601 date-times;
     *   statements are one or two sentences, for example that the information is true
     * @param array{fee?: array{amount: string, currency?: string}} $options
     */
    public function restoreReport(string $name, array $report, array $options = []): Result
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
        return $this->session->run('domain:restore:report', '<update>' . self::open('update') . self::name($name) . '<domain:chg/></domain:update></update>', $ext)->result();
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

    // ── Helpers: several commands for one common task ────────────────────────────────────────

    /**
     * Sets the domain's name servers to exactly this list: adds the missing ones, removes the
     * others, and first creates host objects that do not exist yet.
     *
     * @param list<string|array{name: string, addresses?: list<string>}> $nameservers
     *        a host below this domain (ns1.example.in for example.in) needs its glue addresses
     */
    public function setNameservers(string $name, array $nameservers): NameserverUpdate
    {
        $name = Validate::domainName($name);
        if (!array_is_list($nameservers) || $nameservers === []) {
            throw NixiEppException::validation('nameservers must be a non-empty list');
        }
        $wanted = [];
        $addresses = [];
        foreach ($nameservers as $i => $ns) {
            if (is_array($ns)) {
                Validate::keys($ns, ['name', 'addresses'], "nameservers[$i]");
                $host = Validate::hostName($ns['name'] ?? null, "nameservers[$i].name");
                $addresses[$host] = Validate::ips($ns['addresses'] ?? [], "nameservers[$i].addresses");
            } else {
                $host = Validate::hostName($ns, "nameservers[$i]");
            }
            $wanted[] = $host;
        }
        $wanted = array_values(array_unique($wanted));
        if (count($wanted) > 13) {
            throw NixiEppException::validation('nameservers takes at most 13 names');
        }
        $info = $this->info($name, ['hosts' => 'none']);
        $added = array_values(array_diff($wanted, $info->nameservers));
        $removed = array_values(array_diff($info->nameservers, $wanted));
        if ($added === [] && $removed === []) {
            return new NameserverUpdate($info, $name, [], [], []);
        }
        $created = [];
        if ($added !== []) {
            foreach ($this->hosts->check($added)->items as $item) {
                if ($item->available) {
                    $host = strtolower($item->name);
                    $this->hosts->create($host, $addresses[$host] ?? []);
                    $created[] = $host;
                }
            }
        }
        $changes = [];
        if ($added !== []) {
            $changes['add'] = ['nameservers' => $added];
        }
        if ($removed !== []) {
            $changes['rem'] = ['nameservers' => $removed];
        }
        return new NameserverUpdate($this->update($name, $changes), $name, $added, $removed, $created);
    }

    /** Locks (true) or unlocks (false) the domain against transfers with clientTransferProhibited. */
    public function setLock(string $name, bool $locked): LockUpdate
    {
        $name = Validate::domainName($name);
        $info = $this->info($name, ['hosts' => 'none']);
        if ($info->hasStatus(self::LOCK) === $locked) {
            return new LockUpdate($info, $name, $locked, false);
        }
        $r = $this->update($name, [$locked ? 'add' : 'rem' => ['statuses' => [self::LOCK]]]);
        return new LockUpdate($r, $name, $locked, true);
    }

    /** The domain's auth code, as domain info returns it to the sponsoring registrar (null when it does not). */
    public function getAuthCode(string $name): AuthCodeResult
    {
        $name = Validate::domainName($name);
        $info = $this->info($name, ['hosts' => 'none']);
        return new AuthCodeResult($info, $name, $info->authInfo);
    }

    /** Sets a new auth code (a secure random one when none is given) and returns it. */
    public function resetAuthCode(string $name, ?string $authCode = null): AuthCodeResult
    {
        $name = Validate::domainName($name);
        $code = $authCode === null ? NixiEppClient::generateAuthCode() : Validate::authCode($authCode, 'authCode');
        $r = $this->update($name, ['chg' => ['authInfo' => $code]]);
        return new AuthCodeResult($r, $name, $code);
    }

    /**
     * Sets the contacts of the roles given (the others stay as they are) in one update.
     *
     * @param array{registrant?: string, admin?: string|list<string>, tech?: string|list<string>, billing?: string|list<string>} $contacts
     */
    public function setContacts(string $name, array $contacts): ContactsUpdate
    {
        $name = Validate::domainName($name);
        Validate::keys($contacts, ['registrant', ...self::ROLES], 'contacts');
        if ($contacts === []) {
            throw NixiEppException::validation('contacts must name at least one role');
        }
        $registrant = isset($contacts['registrant']) ? Validate::contactId($contacts['registrant'], 'contacts.registrant') : null;
        $roles = $contacts;
        unset($roles['registrant']);
        $want = self::contacts($roles, 'contacts')['map'];
        $info = $this->info($name, ['hosts' => 'none']);
        $changed = [];
        $add = [];
        $rem = [];
        if ($registrant !== null && strcasecmp($registrant, (string) $info->registrant) !== 0) {
            $changed[] = 'registrant';
        }
        foreach (self::ROLES as $role) {
            if (!isset($want[$role])) {
                continue;
            }
            $have = $info->contacts[$role] ?? [];
            $toAdd = array_values(array_filter($want[$role], static fn (string $id): bool => !self::hasId($have, $id)));
            $toRem = array_values(array_filter($have, static fn (string $id): bool => !self::hasId($want[$role], $id)));
            if ($toAdd === [] && $toRem === []) {
                continue;
            }
            if ($toAdd !== []) {
                $add[$role] = $toAdd;
            }
            if ($toRem !== []) {
                $rem[$role] = $toRem;
            }
            $changed[] = $role;
        }
        if ($changed === []) {
            return new ContactsUpdate($info, $name, []);
        }
        $changes = [];
        if ($add !== []) {
            $changes['add'] = ['contacts' => $add];
        }
        if ($rem !== []) {
            $changes['rem'] = ['contacts' => $rem];
        }
        if (in_array('registrant', $changed, true)) {
            $changes['chg'] = ['registrant' => $registrant];
        }
        return new ContactsUpdate($this->update($name, $changes), $name, $changed);
    }
}
