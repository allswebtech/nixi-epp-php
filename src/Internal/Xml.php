<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Internal;

use AllsWeb\NixiEpp\NixiEppException;

/**
 * Building commands with escaping, and parsing answers safely.
 *
 * Every value that goes into a command passes through esc(): there is no other way
 * user input reaches the XML. Parsing refuses any DOCTYPE or ENTITY (checked in the
 * text before libxml sees it, and again on the parsed document), never substitutes
 * entities, never loads anything from the network, and looks elements up by
 * namespace URI and local name, so the registry may use any prefix.
 *
 * @internal
 */
final class Xml
{
    public const NS_EPP = 'urn:ietf:params:xml:ns:epp-1.0';
    public const NS_DOMAIN = 'urn:ietf:params:xml:ns:domain-1.0';
    public const NS_CONTACT = 'urn:ietf:params:xml:ns:contact-1.0';
    public const NS_HOST = 'urn:ietf:params:xml:ns:host-1.0';
    public const NS_SECDNS = 'urn:ietf:params:xml:ns:secDNS-1.1';
    public const NS_RGP = 'urn:ietf:params:xml:ns:rgp-1.0';
    public const NS_FEE = 'urn:ietf:params:xml:ns:fee-0.7';
    public const NS_IDN = 'urn:ietf:params:xml:ns:idn-1.0';

    /** Escaped text for an element or a double-quoted attribute. */
    public static function esc(string|int $value): string
    {
        $s = (string) $value;
        if (!preg_match('//u', $s)) {
            throw NixiEppException::validation('a value is not valid UTF-8');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|\x{FFFE}|\x{FFFF}/u', $s)) {
            throw NixiEppException::validation('a value holds a control character, which XML cannot carry');
        }
        return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** <tag>escaped value</tag> */
    public static function el(string $tag, string|int $value, string $attributes = ''): string
    {
        return '<' . $tag . $attributes . '>' . self::esc($value) . '</' . $tag . '>';
    }

    /**
     * One <tag>value</tag> per item.
     *
     * @param list<string> $values
     */
    public static function each(string $tag, array $values): string
    {
        $out = '';
        foreach ($values as $v) {
            $out .= self::el($tag, $v);
        }
        return $out;
    }

    /** A complete EPP <command> document around $inner (already built with esc()). */
    public static function command(string $inner, string $extension, string $clTRID): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="no"?>'
            . '<epp xmlns="' . self::NS_EPP . '"><command>' . $inner
            . ($extension !== '' ? '<extension>' . $extension . '</extension>' : '')
            . self::el('clTRID', $clTRID) . '</command></epp>';
    }

    public static function hello(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="no"?><epp xmlns="' . self::NS_EPP . '"><hello/></epp>';
    }

    /**
     * Parses one answer of the registry; returns the <epp> element.
     *
     * @throws NixiEppException protocol
     */
    public static function parse(string $xml): \DOMElement
    {
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $xml)) {
            throw NixiEppException::protocol('the registry answer carries a DOCTYPE or ENTITY declaration, which is refused');
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $errors = [];
        try {
            $ok = $xml !== '' && $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
            // libxml recovers from some errors, an unbound namespace prefix among them, and still
            // builds a tree: such an answer is refused too.
            foreach (libxml_get_errors() as $err) {
                if ($err->level >= LIBXML_ERR_ERROR) {
                    $errors[] = trim($err->message);
                }
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$ok || $doc->documentElement === null) {
            throw NixiEppException::protocol('the registry answer is not well-formed XML');
        }
        if ($errors !== []) {
            throw NixiEppException::protocol('the registry answer is not namespace-well-formed XML (' . Validate::clip($errors[0]) . ')');
        }
        if ($doc->doctype !== null) {
            throw NixiEppException::protocol('the registry answer carries a DOCTYPE, which is refused');
        }
        $root = $doc->documentElement;
        if ($root->namespaceURI !== self::NS_EPP || $root->localName !== 'epp') {
            throw NixiEppException::protocol('the registry answer is not an EPP document');
        }
        return $root;
    }

    /** First child element with this namespace and local name. */
    public static function child(?\DOMElement $el, string $ns, string $local): ?\DOMElement
    {
        if ($el === null) {
            return null;
        }
        for ($n = $el->firstChild; $n !== null; $n = $n->nextSibling) {
            if ($n instanceof \DOMElement && $n->localName === $local && $n->namespaceURI === $ns) {
                return $n;
            }
        }
        return null;
    }

    /** @return list<\DOMElement> */
    public static function children(?\DOMElement $el, string $ns, string $local): array
    {
        $out = [];
        if ($el === null) {
            return $out;
        }
        for ($n = $el->firstChild; $n !== null; $n = $n->nextSibling) {
            if ($n instanceof \DOMElement && $n->localName === $local && $n->namespaceURI === $ns) {
                $out[] = $n;
            }
        }
        return $out;
    }

    /** First child element of any name. */
    public static function firstElement(?\DOMElement $el): ?\DOMElement
    {
        if ($el === null) {
            return null;
        }
        for ($n = $el->firstChild; $n !== null; $n = $n->nextSibling) {
            if ($n instanceof \DOMElement) {
                return $n;
            }
        }
        return null;
    }

    /** Trimmed text of the first matching child, or null. */
    public static function text(?\DOMElement $el, string $ns, string $local): ?string
    {
        $c = self::child($el, $ns, $local);
        return $c === null ? null : trim($c->textContent);
    }

    /** @return list<string> trimmed, non-empty texts of every matching child */
    public static function texts(?\DOMElement $el, string $ns, string $local): array
    {
        $out = [];
        foreach (self::children($el, $ns, $local) as $c) {
            $t = trim($c->textContent);
            if ($t !== '') {
                $out[] = $t;
            }
        }
        return $out;
    }

    public static function attr(?\DOMElement $el, string $name): ?string
    {
        return $el !== null && $el->hasAttribute($name) ? $el->getAttribute($name) : null;
    }

    /** True when this element or one below it is a pw, newPW or authInfo element (any namespace). */
    public static function holdsSecret(\DOMElement $el): bool
    {
        if (in_array($el->localName, ['pw', 'newPW', 'authInfo'], true)) {
            return true;
        }
        foreach ($el->getElementsByTagName('*') as $c) {
            if (in_array($c->localName, ['pw', 'newPW', 'authInfo'], true)) {
                return true;
            }
        }
        return false;
    }
}
