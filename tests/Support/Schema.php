<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Tests\Support;

/** Validates EPP documents against the IETF schemas in tests/xsd (and fee-0.7 from its draft). */
final class Schema
{
    /** @return list<string> the schema errors, empty when valid */
    public static function errors(string $xml): array
    {
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        try {
            if (!$doc->loadXML($xml)) {
                return ['not well-formed'];
            }
            libxml_clear_errors();
            $ok = $doc->schemaValidate(dirname(__DIR__) . '/xsd/all.xsd');
            $errors = array_map(static fn (\LibXMLError $e): string => trim($e->message) . ' (line ' . $e->line . ')', libxml_get_errors());
            libxml_clear_errors();
            return $ok ? [] : ($errors ?: ['invalid']);
        } finally {
            libxml_use_internal_errors($prev);
        }
    }
}
