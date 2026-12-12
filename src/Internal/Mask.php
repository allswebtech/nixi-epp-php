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

    /**
     * Every written form of every secret replaced by ***.
     *
     * @param list<string> $secrets
     */
    public static function text(string $text, array $secrets): string
    {
        $forms = [];
        foreach ($secrets as $secret) {
            if ($secret === '') {
                continue;
            }
            $forms[] = $secret;
            $forms[] = htmlspecialchars($secret, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
            $forms[] = htmlspecialchars($secret, ENT_NOQUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
            $forms[] = htmlspecialchars($secret, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
        }
        if ($forms === []) {
            return $text;
        }
        $forms = array_values(array_unique($forms));
        // Longest first, so a secret that contains another is replaced whole.
        usort($forms, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        return str_replace($forms, self::MASK, $text);
    }
}
