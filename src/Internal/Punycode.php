<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Internal;

/**
 * Punycode decoding (RFC 3492), to show an xn-- name in Unicode without ext-intl. For display
 * only: converting Unicode input to xn-- needs the IDNA mapping rules, which ext-intl provides.
 *
 * @internal
 */
final class Punycode
{
    private const BASE = 36;
    private const TMIN = 1;
    private const TMAX = 26;
    private const SKEW = 38;
    private const DAMP = 700;

    /** Every xn-- label of a domain name decoded; a label that does not decode stays as it is. */
    public static function toUnicode(string $domain): string
    {
        $labels = explode('.', $domain);
        foreach ($labels as $i => $label) {
            if (strncasecmp($label, 'xn--', 4) === 0) {
                $decoded = self::decode(substr($label, 4));
                if ($decoded !== null && $decoded !== '') {
                    $labels[$i] = $decoded;
                }
            }
        }
        return implode('.', $labels);
    }

    /** One Punycode string (without its xn-- prefix) to UTF-8, or null when it is not valid. */
    public static function decode(string $input): ?string
    {
        $n = 128;
        $i = 0;
        $bias = 72;
        $output = [];
        $len = strlen($input);
        $b = strrpos($input, '-');
        $b = $b === false ? 0 : $b;
        for ($j = 0; $j < $b; $j++) {
            $c = ord($input[$j]);
            if ($c >= 0x80) {
                return null;
            }
            $output[] = $c;
        }
        for ($in = $b > 0 ? $b + 1 : 0; $in < $len;) {
            $oldi = $i;
            $w = 1;
            for ($k = self::BASE; ; $k += self::BASE) {
                if ($in >= $len) {
                    return null;
                }
                $digit = self::digit(ord($input[$in++]));
                if ($digit === null || $digit > intdiv(PHP_INT_MAX - $i, $w)) {
                    return null;
                }
                $i += $digit * $w;
                $t = $k <= $bias ? self::TMIN : ($k >= $bias + self::TMAX ? self::TMAX : $k - $bias);
                if ($digit < $t) {
                    break;
                }
                $w *= self::BASE - $t;
            }
            $count = count($output) + 1;
            $bias = self::adapt($i - $oldi, $count, $oldi === 0);
            $n += intdiv($i, $count);
            $i %= $count;
            if ($n > 0x10FFFF || ($n >= 0xD800 && $n <= 0xDFFF)) {
                return null;
            }
            array_splice($output, $i, 0, [$n]);
            $i++;
        }
        $out = '';
        foreach ($output as $cp) {
            $out .= self::utf8($cp);
        }
        return $out;
    }

    private static function digit(int $c): ?int
    {
        return match (true) {
            $c >= 0x30 && $c <= 0x39 => $c - 22,
            $c >= 0x41 && $c <= 0x5A => $c - 0x41,
            $c >= 0x61 && $c <= 0x7A => $c - 0x61,
            default => null,
        };
    }

    private static function adapt(int $delta, int $points, bool $first): int
    {
        $delta = $first ? intdiv($delta, self::DAMP) : $delta >> 1;
        $delta += intdiv($delta, $points);
        $k = 0;
        while ($delta > intdiv((self::BASE - self::TMIN) * self::TMAX, 2)) {
            $delta = intdiv($delta, self::BASE - self::TMIN);
            $k += self::BASE;
        }
        return $k + intdiv((self::BASE - self::TMIN + 1) * $delta, $delta + self::SKEW);
    }

    private static function utf8(int $cp): string
    {
        return match (true) {
            $cp < 0x80 => chr($cp),
            $cp < 0x800 => chr(0xC0 | ($cp >> 6)) . chr(0x80 | ($cp & 0x3F)),
            $cp < 0x10000 => chr(0xE0 | ($cp >> 12)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F)),
            default => chr(0xF0 | ($cp >> 18)) . chr(0x80 | (($cp >> 12) & 0x3F)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F)),
        };
    }
}
