<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Internal;

use AllsWeb\NixiEpp\NixiEppException;

/**
 * Checks every value before it is sent, so a mistake costs no registry round trip.
 * Each failure is a `validation` error that names the field.
 *
 * @internal
 */
final class Validate
{
    private const LABEL = '(?!-)[a-z0-9-]{1,63}(?<!-)';
    private const PHONE = '/^\+[0-9]{1,3}\.[0-9]{1,14}$/';

    private static function fail(string $message): NixiEppException
    {
        return NixiEppException::validation($message);
    }

    /** ASCII letters to lower case, whatever the locale (other bytes stay as they are). */
    public static function lower(string $s): string
    {
        return strtr($s, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }

    /** Characters, not bytes, without needing ext-mbstring. */
    public static function length(string $s): int
    {
        return (int) preg_match_all('/./us', $s);
    }

    private static function string(mixed $v, string $field): string
    {
        if (!is_string($v)) {
            throw self::fail("$field must be a string");
        }
        if (!preg_match('//u', $v)) {
            throw self::fail("$field is not valid UTF-8");
        }
        return $v;
    }

    /**
     * Every A-label decodes, and its U-label keeps the LDH hyphen rules (RFC 5891 §5.4, UTS #46
     * CheckHyphens): no hyphen at either end, no "--" in positions 3 and 4.
     */
    private static function uLabels(string $name, string $raw, string $field): void
    {
        foreach (explode('.', $name) as $label) {
            if (!str_starts_with($label, 'xn--')) {
                continue;
            }
            $u = Punycode::decode(substr($label, 4));
            if ($u === null || $u === '' || preg_match('/^[\x00-\x7F]*$/', $u)) {
                throw self::fail("$field \"" . self::clip($raw) . "\" holds \"$label\", which is not a valid A-label");
            }
            $chars = preg_split('//u', $u, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $why = match (true) {
                $chars[0] === '-' => 'begins with a hyphen',
                end($chars) === '-' => 'ends with a hyphen',
                ($chars[2] ?? '') === '-' && ($chars[3] ?? '') === '-' => 'has "--" in positions 3 and 4',
                default => null,
            };
            if ($why !== null) {
                throw self::fail("$field \"" . self::clip($raw) . "\": the internationalised label of \"$label\" $why, which IDNA does not allow");
            }
        }
    }

    private static function ldhName(string $name): bool
    {
        if (strlen($name) > 253 || !preg_match('/^' . self::LABEL . '(\.' . self::LABEL . ')+$/', $name)) {
            return false;
        }
        foreach (explode('.', $name) as $label) {
            // RFC 5891 §4.2.3.1: "--" in positions 3 and 4 is reserved for A-labels (xn--).
            if (substr($label, 2, 2) === '--' && !str_starts_with($label, 'xn--')) {
                return false;
            }
        }
        return true;
    }

    /**
     * The ASCII (A-label) form of a name. An internationalised name (U-labels) is converted with
     * PHP's intl extension (UTS #46, IDNA2008 rules) when it is installed; without it, such a
     * name is refused with what to do.
     */
    public static function ascii(string $name, string $raw, string $field): string
    {
        if (!preg_match('/[^\x00-\x7F]/', $name)) {
            return $name;
        }
        if (!function_exists('idn_to_ascii')) {
            throw self::fail("$field \"" . self::clip($raw) . '" has non-ASCII characters: install the PHP intl extension so the library can convert it, or pass its A-label (xn--...) form');
        }
        $info = [];
        $out = idn_to_ascii($name, IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_USE_STD3_RULES, INTL_IDNA_VARIANT_UTS46, $info);
        if (!is_string($out) || $out === '' || (is_array($info) && ($info['errors'] ?? 0) !== 0)) {
            throw self::fail("$field \"" . self::clip($raw) . '" is not a valid internationalised domain name');
        }
        return strtolower($out);
    }

    /**
     * The Unicode (U-label) form of a name, for display: with ext-intl when installed, else with
     * the built-in Punycode decoder. A name without xn-- labels is returned as it is.
     */
    public static function unicode(string $ascii): string
    {
        if (stripos($ascii, 'xn--') === false) {
            return $ascii;
        }
        if (function_exists('idn_to_utf8')) {
            $info = [];
            $out = idn_to_utf8($ascii, IDNA_NONTRANSITIONAL_TO_UNICODE | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_USE_STD3_RULES, INTL_IDNA_VARIANT_UTS46, $info);
            if (is_string($out) && $out !== '' && (!is_array($info) || ($info['errors'] ?? 0) === 0)) {
                return $out;
            }
        }
        // Lower case first, as intl's UTS 46 mapping does for ASCII labels.
        return Punycode::toUnicode(self::lower($ascii));
    }

    /** The top-level zones the .IN Registry runs: .in and .भारत. */
    public const TLDS = ['in', 'xn--h2brj9c'];

    /**
     * A name the .IN Registry can hold: two or three labels ending in .in or .भारत (example.in,
     * example.co.in), lower case, internationalised names in their A-label form.
     */
    public static function domainName(mixed $v, string $field = 'name'): string
    {
        $raw = self::string($v, $field);
        $name = self::ascii(rtrim(self::lower(trim($raw)), '.'), $raw, $field);
        if (!self::ldhName($name)) {
            throw self::fail("$field \"" . self::clip($raw) . '" is not a valid domain name (letters, digits and hyphens, labels of 1 to 63 characters, no hyphen at either end, "--" in positions 3 and 4 only for xn--)');
        }
        self::uLabels($name, $raw, $field);
        $labels = explode('.', $name);
        $count = count($labels);
        if (!in_array($labels[$count - 1], self::TLDS, true)) {
            throw self::fail("$field \"" . self::clip($raw) . '" is not a .in or .भारत name (the .IN Registry runs .in, its zones such as .co.in, and .भारत)');
        }
        if ($count > 3) {
            throw self::fail("$field \"" . self::clip($raw) . '" has too many labels (a .IN domain is example.in or example.co.in)');
        }
        return $name;
    }

    /** @return list<string> */
    public static function domainNames(mixed $v, string $field = 'names'): array
    {
        if (!is_array($v) || !array_is_list($v) || $v === []) {
            throw self::fail("$field must be a non-empty list of domain names");
        }
        $out = [];
        foreach ($v as $i => $name) {
            $out[] = self::domainName($name, "{$field}[$i]");
        }
        return array_values(array_unique($out));
    }

    /** Any host name (a name server can be outside .in). */
    public static function hostName(mixed $v, string $field = 'name'): string
    {
        $raw = self::string($v, $field);
        $name = self::ascii(rtrim(self::lower(trim($raw)), '.'), $raw, $field);
        if (!self::ldhName($name)) {
            throw self::fail("$field \"" . self::clip($raw) . '" is not a valid host name');
        }
        self::uLabels($name, $raw, $field);
        return $name;
    }

    /** @return list<string> */
    public static function hostNames(mixed $v, string $field, bool $allowEmpty = false, int $max = 13): array
    {
        if (!is_array($v) || !array_is_list($v) || (!$allowEmpty && $v === [])) {
            throw self::fail("$field must be a " . ($allowEmpty ? '' : 'non-empty ') . 'list of host names');
        }
        $out = [];
        foreach ($v as $i => $name) {
            $out[] = self::hostName($name, "{$field}[$i]");
        }
        $out = array_values(array_unique($out));
        if (count($out) > $max) {
            throw self::fail("$field takes at most $max names");
        }
        return $out;
    }

    /** RFC 5730 clIDType: 3 to 16 characters; printable ASCII without spaces. */
    public static function contactId(mixed $v, string $field = 'id'): string
    {
        $id = self::string($v, $field);
        if (!preg_match('/^[\x21-\x7E]{3,16}$/', $id)) {
            throw self::fail("$field must be 3 to 16 characters: letters, digits and punctuation, no spaces");
        }
        return $id;
    }

    /** @return list<string> */
    public static function contactIds(mixed $v, string $field = 'ids'): array
    {
        if (!is_array($v) || !array_is_list($v) || $v === []) {
            throw self::fail("$field must be a non-empty list of contact ids");
        }
        $out = [];
        foreach ($v as $i => $id) {
            $out[] = self::contactId($id, "{$field}[$i]");
        }
        return array_values(array_unique($out));
    }

    public static function years(mixed $v, string $field = 'years'): int
    {
        if (!is_int($v) || $v < 1 || $v > 10) {
            throw self::fail("$field must be a whole number from 1 to 10");
        }
        return $v;
    }

    /**
     * An auth code (authInfo) to send: 6 to 64 printable ASCII characters, no spaces.
     * The XML type allows more, but these are what every registrar system can store and type.
     */
    public static function authCode(#[\SensitiveParameter] mixed $v, string $field = 'authInfo'): string
    {
        $code = self::string($v, $field);
        if (!preg_match('/^[\x21-\x7E]{6,64}$/', $code)) {
            throw self::fail("$field must be 6 to 64 printable ASCII characters without spaces");
        }
        return $code;
    }

    /** A calendar date: YYYY-MM-DD, or an ISO 8601 date-time whose UTC date is used. */
    public static function date(mixed $v, string $field): string
    {
        $s = trim(self::string($v, $field));
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
            if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[1] < 1) {
                throw self::fail("$field \"" . self::clip($s) . '" is not a real calendar date');
            }
            return $s;
        }
        $utc = Dates::iso($s);
        if ($utc === null) {
            throw self::fail("$field must be a date (YYYY-MM-DD) or an ISO 8601 date-time");
        }
        return substr($utc, 0, 10);
    }

    /** An ISO 8601 date-time with a time zone, returned in UTC. */
    public static function dateTime(mixed $v, string $field): string
    {
        $s = trim(self::string($v, $field));
        $utc = Dates::iso($s);
        if ($utc === null || !preg_match('/T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/i', $s)) {
            throw self::fail("$field must be an ISO 8601 date-time with a time zone, for example 2026-12-01T10:00:00Z");
        }
        return $utc;
    }

    public static function phone(mixed $v, string $field): string
    {
        $p = trim(self::string($v, $field));
        if (!preg_match(self::PHONE, $p)) {
            throw self::fail("$field must be in the EPP form +CC.NUMBER, for example +91.9876543210");
        }
        return $p;
    }

    public static function email(mixed $v, string $field = 'email'): string
    {
        $e = trim(self::string($v, $field));
        if (strlen($e) > 254 || !preg_match('/^[^\s@<>"]+@[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)+$/', $e)) {
            throw self::fail("$field is not a valid email address");
        }
        return $e;
    }

    public static function countryCode(mixed $v, string $field = 'cc'): string
    {
        $cc = strtoupper(trim(self::string($v, $field)));
        if (!preg_match('/^[A-Z]{2}$/', $cc)) {
            throw self::fail("$field must be an ISO 3166 two-letter country code, for example IN");
        }
        return $cc;
    }

    /**
     * Text for the international postal address. The registry accepts only printable ASCII
     * there (its error #10007, EPP 2005 "string contains non-ASCII characters").
     */
    public static function postal(mixed $v, string $field, int $max = 255): string
    {
        $s = trim(self::string($v, $field));
        if ($s === '') {
            throw self::fail("$field is required");
        }
        if (preg_match('/[^\x20-\x7E]/', $s)) {
            throw self::fail("$field must be plain ASCII (English letters, digits and punctuation): the registry refuses other characters in the international address (EPP 2005)");
        }
        if (strlen($s) > $max) {
            throw self::fail("$field is longer than $max characters");
        }
        return $s;
    }

    /** Free text (a restore report statement, a status reason). */
    public static function text(mixed $v, string $field, int $max = 1000): string
    {
        $s = trim(self::string($v, $field));
        if ($s === '') {
            throw self::fail("$field is required");
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $s)) {
            throw self::fail("$field holds a control character");
        }
        if (self::length($s) > $max) {
            throw self::fail("$field is longer than $max characters");
        }
        return $s;
    }

    public static function ip(mixed $v, string $field): string
    {
        $ip = strtolower(trim(self::string($v, $field)));
        $packed = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : @inet_pton($ip);
        $canonical = $packed === false ? false : inet_ntop($packed);
        if ($canonical === false) {
            throw self::fail("$field \"" . self::clip($ip) . '" is not an IPv4 or IPv6 address');
        }
        // One written form per address (2001:DB8:0::1 and 2001:db8::1 are the same).
        return $canonical;
    }

    /** The one written form of an address the registry returns (never throws). */
    public static function canonicalIp(string $ip): string
    {
        $packed = @inet_pton(trim($ip));
        $out = $packed === false ? false : inet_ntop($packed);
        return $out === false ? strtolower(trim($ip)) : $out;
    }

    /** True for a host name inside a zone of the .IN Registry: such a host needs glue addresses. */
    public static function inRegistryZone(string $hostName): bool
    {
        $dot = strrpos($hostName, '.');
        return $dot !== false && in_array(substr($hostName, $dot + 1), self::TLDS, true);
    }

    /**
     * Blocks that are never a name server's address. The registry refuses them (OT&E: 2306
     * "forbidden by rule for 192.0.2.0/24, Reserved for TEST-NET-1 RFC5737").
     */
    private const NOT_PUBLIC = [
        ['0.0.0.0/32', 'the unspecified address'], ['0.0.0.0/8', 'a "this network" address (RFC 1122)'],
        ['10.0.0.0/8', 'a private address (RFC 1918)'], ['100.64.0.0/10', 'a shared address (carrier-grade NAT, RFC 6598)'],
        ['127.0.0.0/8', 'a loopback address'], ['169.254.0.0/16', 'a link-local address'],
        ['172.16.0.0/12', 'a private address (RFC 1918)'], ['192.0.0.0/24', 'an IETF protocol assignment (RFC 6890)'],
        ['192.0.2.0/24', 'a documentation address (TEST-NET-1, RFC 5737)'], ['192.88.99.0/24', 'a 6to4 relay address (RFC 7526)'],
        ['192.168.0.0/16', 'a private address (RFC 1918)'], ['198.18.0.0/15', 'a benchmarking address (RFC 2544)'],
        ['198.51.100.0/24', 'a documentation address (TEST-NET-2, RFC 5737)'], ['203.0.113.0/24', 'a documentation address (TEST-NET-3, RFC 5737)'],
        ['224.0.0.0/4', 'a multicast address'], ['255.255.255.255/32', 'the broadcast address'],
        ['240.0.0.0/4', 'a reserved address (RFC 1112)'],
        ['::/128', 'the unspecified address'], ['::1/128', 'the loopback address'],
        ['::ffff:0:0/96', 'an IPv4-mapped address: give the IPv4 address itself'], ['64:ff9b::/96', 'an IPv4/IPv6 translation address (RFC 6052)'],
        ['64:ff9b:1::/48', 'an IPv4/IPv6 translation address (RFC 8215)'], ['100::/64', 'a discard address (RFC 6666)'],
        ['2001::/32', 'a Teredo address (RFC 4380)'], ['2001:2::/48', 'a benchmarking address (RFC 5180)'],
        ['2001:10::/28', 'an ORCHID address (RFC 4843)'], ['2001:db8::/32', 'a documentation address (RFC 3849)'],
        ['2002::/16', 'a 6to4 address (RFC 3056)'], ['3fff::/20', 'a documentation address (RFC 9637)'],
        ['fc00::/7', 'a unique local address (RFC 4193)'], ['fe80::/10', 'a link-local address'],
        ['fec0::/10', 'a site-local address (deprecated)'], ['ff00::/8', 'a multicast address'],
    ];

    /**
     * Name server (glue) addresses: valid, and public. Use it for addresses that are added; an
     * address being removed may be anything. $documentation lets RFC 5737 and RFC 3849 addresses
     * through, for a test registry only (the allowDocumentationAddresses option).
     *
     * @return list<string>
     */
    public static function hostAddresses(mixed $v, string $field, bool $documentation = false): array
    {
        $out = self::ips($v, $field);
        foreach ($out as $i => $ip) {
            $why = self::notPublic($ip);
            if ($documentation && $why !== null && str_starts_with($why, 'a documentation address')) {
                continue;
            }
            if ($why !== null) {
                throw self::fail("{$field}[$i] $ip is $why: the registry refuses it as a name server address; give the server's public IP address");
            }
        }
        return $out;
    }

    /** Why this canonical address cannot be a name server's, or null when it can. */
    private static function notPublic(string $ip): ?string
    {
        $packed = (string) inet_pton($ip);
        foreach (self::NOT_PUBLIC as [$cidr, $why]) {
            [$net, $bits] = explode('/', $cidr);
            $netPacked = (string) inet_pton($net);
            if (strlen($netPacked) === strlen($packed) && self::prefixMatch($packed, $netPacked, (int) $bits)) {
                return $why;
            }
        }
        if (strlen($packed) === 16 && (ord($packed[0]) & 0xE0) !== 0x20) {
            return 'not a global unicast address (2000::/3)';
        }
        return null;
    }

    private static function prefixMatch(string $a, string $b, int $bits): bool
    {
        $whole = intdiv($bits, 8);
        if (strncmp($a, $b, $whole) !== 0) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($a[$whole]) & $mask) === (ord($b[$whole]) & $mask);
    }

    /** @return list<string> */
    public static function ips(mixed $v, string $field): array
    {
        if (!is_array($v) || !array_is_list($v)) {
            throw self::fail("$field must be a list of IP addresses");
        }
        $out = [];
        foreach ($v as $i => $ip) {
            $out[] = self::ip($ip, "{$field}[$i]");
        }
        $out = array_values(array_unique($out));
        if (count($out) > 13) {
            throw self::fail("$field takes at most 13 addresses");
        }
        return $out;
    }

    /**
     * @param list<string> $allowed
     * @return list<string>
     */
    public static function statuses(mixed $v, string $field, array $allowed): array
    {
        if (!is_array($v) || !array_is_list($v)) {
            throw self::fail("$field must be a list of status values");
        }
        $out = [];
        foreach ($v as $s) {
            if (!is_string($s) || !in_array($s, $allowed, true)) {
                throw self::fail("$field: a client may set only " . implode(', ', $allowed));
            }
            $out[] = $s;
        }
        return array_values(array_unique($out));
    }

    /**
     * @template T of string
     * @param list<T> $allowed
     * @return T
     */
    public static function oneOf(mixed $v, array $allowed, string $field): string
    {
        if (!is_string($v) || !in_array($v, $allowed, true)) {
            throw self::fail("$field must be one of " . implode(', ', $allowed));
        }
        return $v;
    }

    /** A money amount as the fee extension writes it. */
    public static function amount(mixed $v, string $field): string
    {
        $s = is_int($v) ? (string) $v : (is_string($v) ? trim($v) : '');
        if (!preg_match('/^\d{1,12}(\.\d{1,6})?$/', $s)) {
            throw self::fail("$field must be a non-negative decimal amount as a string, for example \"20.00\"");
        }
        return $s;
    }

    public static function currency(mixed $v, string $field): string
    {
        $c = is_string($v) ? strtoupper(trim($v)) : '';
        if (!preg_match('/^[A-Z]{3}$/', $c)) {
            throw self::fail("$field must be a three-letter currency code, for example USD");
        }
        return $c;
    }

    /**
     * One DS record (RFC 5910 dsData).
     *
     * @return array{keyTag: int, alg: int, digestType: int, digest: string}
     */
    public static function dsData(mixed $v, string $field): array
    {
        if (!is_array($v)) {
            throw self::fail("$field must be an array with keyTag, alg, digestType and digest");
        }
        $int = static function (string $key, int $max) use ($v, $field): int {
            $n = $v[$key] ?? null;
            if (!is_int($n) || $n < 0 || $n > $max) {
                throw self::fail("$field.$key must be a whole number from 0 to $max");
            }
            return $n;
        };
        $digest = is_string($v['digest'] ?? null) ? strtoupper(preg_replace('/\s+/', '', $v['digest']) ?? '') : '';
        if (!preg_match('/^(?:[0-9A-F]{2}){1,128}$/', $digest)) {
            throw self::fail("$field.digest must be a hexadecimal digest");
        }
        return ['keyTag' => $int('keyTag', 65535), 'alg' => $int('alg', 255), 'digestType' => $int('digestType', 255), 'digest' => $digest];
    }

    /** @return list<array{keyTag: int, alg: int, digestType: int, digest: string}> */
    public static function dsList(mixed $v, string $field): array
    {
        if (!is_array($v) || !array_is_list($v) || $v === []) {
            throw self::fail("$field must be a non-empty list of DS records");
        }
        $out = [];
        foreach ($v as $i => $ds) {
            $out[] = self::dsData($ds, "{$field}[$i]");
        }
        return $out;
    }

    /** Message ids of the poll queue are tokens the registry chose. */
    public static function messageId(mixed $v): string
    {
        $id = is_int($v) ? (string) $v : (is_string($v) ? trim($v) : '');
        if (!preg_match('/^[\x21-\x7E]{1,64}$/', $id)) {
            throw self::fail('the message id must be the id given by poll request()');
        }
        return $id;
    }

    /**
     * Only these keys may be present.
     *
     * @param array<mixed> $v
     * @param list<string> $known
     */
    public static function keys(array $v, array $known, string $field): void
    {
        foreach (array_keys($v) as $k) {
            if (!in_array($k, $known, true)) {
                throw self::fail("$field has an unknown key \"" . self::clip((string) $k) . '" (known: ' . implode(', ', $known) . ')');
            }
        }
    }

    /** A value short enough to quote in a message. */
    public static function clip(string $s): string
    {
        $s = preg_replace('/[^\x20-\x7E]/', '?', $s) ?? '';
        return strlen($s) > 80 ? substr($s, 0, 77) . '...' : $s;
    }
}
