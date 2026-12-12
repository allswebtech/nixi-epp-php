<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Internal;

/**
 * ISO 8601 dates, always returned in UTC as 2026-12-12T08:30:00.000Z.
 *
 * @internal
 */
final class Dates
{
    /** UTC ISO 8601 with milliseconds, or null when $value is not a real ISO 8601 date(-time). */
    public static function iso(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $v = trim($value);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[Tt ](\d{2}):(\d{2})(?::(\d{2})(?:[.,](\d+))?)?)?\s*([Zz]|[+-]\d{2}(?::?\d{2})?)?$/', $v, $m)) {
            return null;
        }
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        $h = (int) ($m[4] ?? 0);
        $mi = (int) ($m[5] ?? 0);
        $s = (int) ($m[6] ?? 0);
        if ($y < 1 || !checkdate($mo, $d, $y) || $h > 23 || $mi > 59 || $s > 60) {
            return null;
        }
        $fraction = substr(str_pad($m[7] ?? '', 6, '0'), 0, 6);
        $zone = $m[8] ?? '';
        if ($zone === '' || strtoupper($zone) === 'Z') {
            $zone = '+00:00';
        } elseif (strlen($zone) === 3) {
            $zone .= ':00';
        } elseif (strlen($zone) === 5) {
            $zone = substr($zone, 0, 3) . ':' . substr($zone, 3);
        }
        $dt = \DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s.uP',
            sprintf('%04d-%02d-%02d %02d:%02d:%02d.%s%s', $y, $mo, $d, $h, $mi, min($s, 59), $fraction, $zone),
        );
        if ($dt === false) {
            return null;
        }
        return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /** The UTC calendar day of an ISO 8601 value (YYYY-MM-DD), or null. */
    public static function day(?string $value): ?string
    {
        $iso = self::iso($value);
        return $iso === null ? null : substr($iso, 0, 10);
    }
}
