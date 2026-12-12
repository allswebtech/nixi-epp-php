<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Internal;

use AllsWeb\NixiEpp\Greeting;
use AllsWeb\NixiEpp\NixiEppException;
use AllsWeb\NixiEpp\Result\Result;

/**
 * One parsed <response> of the registry.
 *
 * @internal
 */
final class Response
{
    /**
     * @param list<string> $reasons extValue reasons and values that hold no secret (not yet masked)
     */
    private function __construct(
        public readonly int $code,
        public readonly string $message,
        public readonly array $reasons,
        public readonly ?string $clTRID,
        public readonly ?string $svTRID,
        public readonly ?\DOMElement $resData,
        public readonly ?\DOMElement $extension,
        public readonly ?int $queueCount,
        public readonly ?string $queueId,
        public readonly ?string $queueDate,
        public readonly ?string $queueMessage,
    ) {
    }

    /** @throws NixiEppException protocol */
    public static function parse(string $xml): self
    {
        $epp = Xml::parse($xml);
        $res = Xml::child($epp, Xml::NS_EPP, 'response');
        if ($res === null) {
            throw NixiEppException::protocol('the registry sent something other than a <response> to a command');
        }
        $results = Xml::children($res, Xml::NS_EPP, 'result');
        if ($results === []) {
            throw NixiEppException::protocol('the registry response has no <result>');
        }
        $first = $results[0];
        $code = Xml::attr($first, 'code');
        if ($code === null || !preg_match('/^[12][0-9]{3}$/', $code)) {
            throw NixiEppException::protocol('the registry response has no valid result code');
        }
        $reasons = [];
        foreach ($results as $r) {
            foreach (Xml::children($r, Xml::NS_EPP, 'extValue') as $ev) {
                $reason = Xml::text($ev, Xml::NS_EPP, 'reason');
                if ($reason !== null && $reason !== '') {
                    $reasons[] = $reason;
                }
                $value = Xml::child($ev, Xml::NS_EPP, 'value');
                if ($value !== null && !Xml::holdsSecret($value)) {
                    $t = trim(preg_replace('/\s+/', ' ', $value->textContent) ?? '');
                    if ($t !== '') {
                        $reasons[] = $t;
                    }
                }
            }
            foreach (Xml::children($r, Xml::NS_EPP, 'value') as $value) {
                if (!Xml::holdsSecret($value)) {
                    $t = trim(preg_replace('/\s+/', ' ', $value->textContent) ?? '');
                    if ($t !== '') {
                        $reasons[] = $t;
                    }
                }
            }
        }
        $q = Xml::child($res, Xml::NS_EPP, 'msgQ');
        $count = Xml::attr($q, 'count');
        $tr = Xml::child($res, Xml::NS_EPP, 'trID');
        return new self(
            (int) $code,
            trim(preg_replace('/\s+/', ' ', Xml::text($first, Xml::NS_EPP, 'msg') ?? '') ?? ''),
            array_values(array_unique($reasons)),
            Xml::text($tr, Xml::NS_EPP, 'clTRID'),
            Xml::text($tr, Xml::NS_EPP, 'svTRID'),
            Xml::child($res, Xml::NS_EPP, 'resData'),
            Xml::child($res, Xml::NS_EPP, 'extension'),
            $count !== null && preg_match('/^[0-9]+$/', $count) === 1 ? (int) $count : null,
            Xml::attr($q, 'id'),
            Dates::iso(Xml::text($q, Xml::NS_EPP, 'qDate')),
            Xml::text($q, Xml::NS_EPP, 'msg'),
        );
    }

    /** @throws NixiEppException protocol */
    public static function greeting(string $xml): Greeting
    {
        $epp = Xml::parse($xml);
        $g = Xml::child($epp, Xml::NS_EPP, 'greeting');
        if ($g === null) {
            throw NixiEppException::protocol('the registry did not start with a <greeting>');
        }
        $menu = Xml::child($g, Xml::NS_EPP, 'svcMenu');
        return new Greeting(
            Xml::text($g, Xml::NS_EPP, 'svID') ?? '',
            Dates::iso(Xml::text($g, Xml::NS_EPP, 'svDate')),
            Xml::texts($menu, Xml::NS_EPP, 'objURI'),
            Xml::texts(Xml::child($menu, Xml::NS_EPP, 'svcExtension'), Xml::NS_EPP, 'extURI'),
        );
    }

    public function result(): Result
    {
        return new Result($this->code, $this->message, $this->clTRID, $this->svTRID);
    }

    /** The element inside <resData> with this namespace and local name. */
    public function data(string $ns, string $local): ?\DOMElement
    {
        return Xml::child($this->resData, $ns, $local);
    }

    /** The element inside <extension> with this namespace and local name. */
    public function ext(string $ns, string $local): ?\DOMElement
    {
        return Xml::child($this->extension, $ns, $local);
    }
}
