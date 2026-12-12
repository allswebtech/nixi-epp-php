<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Internal;

/**
 * Hides secrets before anything is logged or put into an error message.
 *
 * In XML: the content of every <pw> and <newPW> element (whatever its prefix) and the whole
 * content of every <authInfo> element, at any depth. In free text (the registry's messages and
 * reasons, which may quote what they were sent): every written form of each known secret.
 *
 * @internal
 */
final class Mask
{
    public const MASK = '***';

    public static function xml(string $xml): string
    {
        // authInfo first: it can hold <pw> or <ext>, both secret.
        $out = preg_replace(
            '#<((?:[A-Za-z_][\w.-]*:)?authInfo)(\s[^>]*)?>.*?</\1\s*>#s',
            '<$1$2>' . self::MASK . '</$1>',
            $xml,
        ) ?? self::MASK;
        $out = preg_replace(
            '#<((?:[A-Za-z_][\w.-]*:)?(?:pw|newPW))(\s[^>]*)?>.*?</\1\s*>#s',
            '<$1$2>' . self::MASK . '</$1>',
            $out,
        ) ?? self::MASK;
        // A truncated or broken document: an element that opens and never closes hides
        // everything after it.
        $out = preg_replace(
            '#(<(?:[A-Za-z_][\w.-]*:)?authInfo(?:\s[^>]*)?(?<!/)>)(?!\*\*\*</).*#s',
            '$1' . self::MASK,
            $out,
        ) ?? self::MASK;
        return preg_replace(
            '#(<(?:[A-Za-z_][\w.-]*:)?(?:pw|newPW)(?:\s[^>]*)?(?<!/)>)(?!\*\*\*</).*#s',
            '$1' . self::MASK,
            $out,
        ) ?? self::MASK;
    }

    private const NAMED = ['&' => ['&amp;'], '<' => ['&lt;'], '>' => ['&gt;'], '"' => ['&quot;'], "'" => ['&apos;']];

    /**
     * Every written form of every secret replaced by ***: as is, and with any of its characters
     * written as an XML entity (by name, or by decimal or hexadecimal number), each one
     * independently, since registries escape differently (some only "&").
     *
     * @param list<string> $secrets
     */
    public static function text(string $text, array $secrets): string
    {
        $secrets = array_values(array_unique(array_filter($secrets, static fn (string $s): bool => $s !== '')));
        if ($secrets === [] || $text === '') {
            return $text;
        }
        // Longest first, so a secret that contains another is replaced whole.
        usort($secrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($secrets as $secret) {
            $pattern = self::pattern($secret);
            $out = $pattern === null ? null : preg_replace($pattern, self::MASK, $text);
            $text = $out ?? str_replace($secret, self::MASK, $text);
        }
        return $text;
    }

    /** A regular expression that matches a secret in every escaped form. */
    private static function pattern(string $secret): ?string
    {
        $chars = preg_split('//u', $secret, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            return null; // not UTF-8: plain replacement only
        }
        $parts = [];
        foreach ($chars as $ch) {
            $cp = self::codePoint($ch);
            $alts = [preg_quote($ch, '/'), '&#0*' . $cp . ';', '(?i:&#x0*' . dechex($cp) . ';)'];
            foreach (self::NAMED[$ch] ?? [] as $named) {
                $alts[] = preg_quote($named, '/');
            }
            $parts[] = '(?:' . implode('|', $alts) . ')';
        }
        return '/' . implode('', $parts) . '/u';
    }

    /** The Unicode code point of one UTF-8 character (no mbstring needed). */
    private static function codePoint(string $ch): int
    {
        $n = strlen($ch);
        $b = [];
        for ($i = 0; $i < $n; $i++) {
            $b[] = ord($ch[$i]);
        }
        return match (true) {
            $n === 1 => $b[0],
            $n === 2 => (($b[0] & 0x1F) << 6) | ($b[1] & 0x3F),
            $n === 3 => (($b[0] & 0x0F) << 12) | (($b[1] & 0x3F) << 6) | ($b[2] & 0x3F),
            default => (($b[0] & 0x07) << 18) | (($b[1] & 0x3F) << 12) | (($b[2] & 0x3F) << 6) | ($b[3] & 0x3F),
        };
    }
}
