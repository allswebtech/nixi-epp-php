<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Command;

use AllsWeb\NixiEpp\Internal\Dates;
use AllsWeb\NixiEpp\Internal\Parse;
use AllsWeb\NixiEpp\Internal\Session;
use AllsWeb\NixiEpp\Internal\Validate;
use AllsWeb\NixiEpp\Internal\Xml;
use AllsWeb\NixiEpp\NixiEppClient;
use AllsWeb\NixiEpp\NixiEppException;
use AllsWeb\NixiEpp\Result\ContactActionResult;
use AllsWeb\NixiEpp\Result\ContactCheckResult;
use AllsWeb\NixiEpp\Result\ContactCreateResult;
use AllsWeb\NixiEpp\Result\ContactInfo;

/**
 * Contact commands (RFC 5733). Use it as $client->contact.
 *
 * Addresses go out as the international postal form (type "int"), which the registry takes in
 * printable ASCII only: other characters are refused here, with the field named.
 */
final class ContactCommands
{
    private const NS = Xml::NS_CONTACT;
    /** The statuses a registrar may add or remove. */
    public const CLIENT_STATUSES = ['clientDeleteProhibited', 'clientTransferProhibited', 'clientUpdateProhibited'];
    private const FIELDS = ['name', 'org', 'street', 'city', 'sp', 'pc', 'cc', 'voice', 'fax', 'email', 'authInfo'];

    /** @internal */
    public function __construct(private readonly Session $session)
    {
    }

    private static function open(string $element): string
    {
        return '<contact:' . $element . ' xmlns:contact="' . self::NS . '">';
    }

    /**
     * @param list<string> $ids
     */
    public function check(array $ids): ContactCheckResult
    {
        $ids = Validate::contactIds($ids);
        $res = $this->session->run('contact:check', '<check>' . self::open('check') . Xml::each('contact:id', $ids) . '</contact:check></check>');
        return new ContactCheckResult($res->result(), Parse::contactItems($res->data(self::NS, 'chkData')));
    }

    /** @param array{authInfo?: string} $options authInfo: to see a contact another registrar sponsors */
    public function info(string $id, #[\SensitiveParameter] array $options = []): ContactInfo
    {
        $id = Validate::contactId($id);
        Validate::keys($options, ['authInfo'], 'options');
        $secrets = [];
        $auth = '';
        if (isset($options['authInfo'])) {
            $code = Validate::authCode($options['authInfo'], 'options.authInfo');
            $secrets[] = $code;
            $auth = '<contact:authInfo>' . Xml::el('contact:pw', $code) . '</contact:authInfo>';
        }
        $res = $this->session->run('contact:info', '<info>' . self::open('info') . Xml::el('contact:id', $id) . $auth . '</contact:info></info>', '', $secrets);
        $d = $res->data(self::NS, 'infData');
        $postal = null;
        foreach (Xml::children($d, self::NS, 'postalInfo') as $p) {
            if ($postal === null || Xml::attr($p, 'type') === 'int') {
                $postal = $p;
            }
        }
        $addr = Xml::child($postal, self::NS, 'addr');
        $pw = Xml::text(Xml::child($d, self::NS, 'authInfo'), self::NS, 'pw');
        $dates = [];
        foreach (['crDate', 'upDate', 'trDate'] as $k) {
            $dates[$k] = Dates::iso(Xml::text($d, self::NS, $k));
        }
        return new ContactInfo(
            $res->result(),
            Xml::text($d, self::NS, 'id') ?? $id,
            Xml::text($d, self::NS, 'roid'),
            Parse::statuses($d, self::NS),
            Xml::text($postal, self::NS, 'name'),
            Xml::text($postal, self::NS, 'org'),
            Xml::texts($addr, self::NS, 'street'),
            Xml::text($addr, self::NS, 'city'),
            Xml::text($addr, self::NS, 'sp'),
            Xml::text($addr, self::NS, 'pc'),
            Xml::text($addr, self::NS, 'cc'),
            Xml::text($d, self::NS, 'voice'),
            Xml::text($d, self::NS, 'fax'),
            Xml::text($d, self::NS, 'email'),
            Xml::text($d, self::NS, 'clID'),
            Xml::text($d, self::NS, 'crID'),
            Xml::text($d, self::NS, 'upID'),
            $dates['crDate'],
            $dates['upDate'],
            $dates['trDate'],
            Parse::dates($dates),
            $pw === '' ? null : $pw,
        );
    }

    /** @return list<string> */
    private static function street(mixed $v, string $field): array
    {
        $lines = is_string($v) ? [$v] : $v;
        if (!is_array($lines) || !array_is_list($lines)) {
            throw NixiEppException::validation("$field must be a list of 1 to 3 lines");
        }
        $out = [];
        foreach ($lines as $i => $line) {
            if (is_string($line) && trim($line) === '') {
                continue;
            }
            $out[] = Validate::postal($line, "{$field}[$i]");
        }
        if (count($out) < 1 || count($out) > 3) {
            throw NixiEppException::validation("$field needs 1 to 3 lines");
        }
        return $out;
    }

    /**
     * The postal address XML from validated fields.
     *
     * @param array<string, mixed> $c
     */
    private static function addr(array $c, string $prefix): string
    {
        $street = self::street($c['street'] ?? null, $prefix . 'street');
        return '<contact:addr>' . Xml::each('contact:street', $street)
            . Xml::el('contact:city', Validate::postal($c['city'] ?? null, $prefix . 'city'))
            . (isset($c['sp']) && $c['sp'] !== '' ? Xml::el('contact:sp', Validate::postal($c['sp'], $prefix . 'sp')) : '')
            . (isset($c['pc']) && $c['pc'] !== '' ? Xml::el('contact:pc', Validate::postal($c['pc'], $prefix . 'pc', 16)) : '')
            . Xml::el('contact:cc', Validate::countryCode($c['cc'] ?? null, $prefix . 'cc')) . '</contact:addr>';
    }

    /**
     * Creates a contact.
     *
     * @param array{id?: string, name: string, org?: string, street: list<string>, city: string, sp?: string,
     *   pc?: string, cc: string, voice: string, fax?: string, email: string, authInfo?: string} $contact
     *        voice and fax in the form +CC.NUMBER; cc is a two-letter country code; id is generated from the
     *        client's contactIdPrefix and authInfo is generated, when not given
     */
    public function create(#[\SensitiveParameter] array $contact): ContactCreateResult
    {
        Validate::keys($contact, ['id', ...self::FIELDS], 'contact');
        $id = isset($contact['id']) ? Validate::contactId($contact['id']) : NixiEppClient::generateContactId($this->session->contactIdPrefix());
        $authInfo = isset($contact['authInfo']) ? Validate::authCode($contact['authInfo']) : NixiEppClient::generateAuthCode();
        $inner = '<create>' . self::open('create') . Xml::el('contact:id', $id)
            . '<contact:postalInfo type="int">' . Xml::el('contact:name', Validate::postal($contact['name'] ?? null, 'name'))
            . (isset($contact['org']) && $contact['org'] !== '' ? Xml::el('contact:org', Validate::postal($contact['org'], 'org')) : '')
            . self::addr($contact, '') . '</contact:postalInfo>'
            . Xml::el('contact:voice', Validate::phone($contact['voice'] ?? null, 'voice'))
            . (isset($contact['fax']) && $contact['fax'] !== '' ? Xml::el('contact:fax', Validate::phone($contact['fax'], 'fax')) : '')
            . Xml::el('contact:email', Validate::email($contact['email'] ?? null))
            . '<contact:authInfo>' . Xml::el('contact:pw', $authInfo) . '</contact:authInfo></contact:create></create>';
        $res = $this->session->run('contact:create', $inner, '', [$authInfo]);
        $d = $res->data(self::NS, 'creData');
        $crDate = Dates::iso(Xml::text($d, self::NS, 'crDate'));
        return new ContactCreateResult($res->result(), Xml::text($d, self::NS, 'id') ?? $id, $crDate, Parse::dates(['crDate' => $crDate]), $authInfo);
    }

    /**
     * Changes a contact.
     *
     * @param array{add?: array{statuses?: list<string>}, rem?: array{statuses?: list<string>}, chg?: array<string, mixed>} $changes
     *        chg takes name, org, street, city, sp, pc, cc, voice, fax, email, authInfo: only the fields given change,
     *        fax '' clears the fax, and an address change needs street, city and cc together
     */
    public function update(string $id, #[\SensitiveParameter] array $changes): ContactActionResult
    {
        $id = Validate::contactId($id);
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
            Validate::keys($c, ['statuses'], "changes.$op");
            $part = '';
            foreach (Validate::statuses($c['statuses'] ?? [], "changes.$op.statuses", self::CLIENT_STATUSES) as $s) {
                $part .= '<contact:status s="' . Xml::esc($s) . '"/>';
            }
            if ($part !== '') {
                $xml .= '<contact:' . $op . '>' . $part . '</contact:' . $op . '>';
            }
        }
        $secrets = [];
        if (isset($changes['chg'])) {
            $c = $changes['chg'];
            if (!is_array($c)) {
                throw NixiEppException::validation('changes.chg must be an array');
            }
            Validate::keys($c, self::FIELDS, 'changes.chg');
            $postal = '';
            if (isset($c['name'])) {
                $postal .= Xml::el('contact:name', Validate::postal($c['name'], 'changes.chg.name'));
            }
            if (isset($c['org'])) {
                $postal .= Xml::el('contact:org', Validate::postal($c['org'], 'changes.chg.org'));
            }
            if (array_intersect(['street', 'city', 'sp', 'pc', 'cc'], array_keys($c)) !== []) {
                $postal .= self::addr($c, 'changes.chg.');
            }
            $chg = $postal !== '' ? '<contact:postalInfo type="int">' . $postal . '</contact:postalInfo>' : '';
            if (isset($c['voice'])) {
                $chg .= Xml::el('contact:voice', Validate::phone($c['voice'], 'changes.chg.voice'));
            }
            if (isset($c['fax'])) {
                $chg .= $c['fax'] === '' ? '<contact:fax/>' : Xml::el('contact:fax', Validate::phone($c['fax'], 'changes.chg.fax'));
            }
            if (isset($c['email'])) {
                $chg .= Xml::el('contact:email', Validate::email($c['email'], 'changes.chg.email'));
            }
            if (isset($c['authInfo'])) {
                $code = Validate::authCode($c['authInfo'], 'changes.chg.authInfo');
                $secrets[] = $code;
                $chg .= '<contact:authInfo>' . Xml::el('contact:pw', $code) . '</contact:authInfo>';
            }
            if ($chg !== '') {
                $xml .= '<contact:chg>' . $chg . '</contact:chg>';
            }
        }
        if ($xml === '') {
            throw NixiEppException::validation('changes holds nothing to change');
        }
        return new ContactActionResult($this->session->run('contact:update', '<update>' . self::open('update') . Xml::el('contact:id', $id) . $xml . '</contact:update></update>', '', $secrets)->result(), $id);
    }

    public function delete(string $id): ContactActionResult
    {
        $id = Validate::contactId($id);
        return new ContactActionResult($this->session->run('contact:delete', '<delete>' . self::open('delete') . Xml::el('contact:id', $id) . '</contact:delete></delete>')->result(), $id);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['session' => $this->session];
    }
}
