<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Internal;

use AllsWeb\NixiEpp\Result\CheckItem;
use AllsWeb\NixiEpp\Result\Fee;
use AllsWeb\NixiEpp\Result\FeeQuote;

/**
 * Shared pieces of answer parsing.
 *
 * @internal
 */
final class Parse
{
    /**
     * The <cd> items of a domain, contact or host chkData.
     *
     * @param array<string, FeeQuote> $fees by lower-case name
     * @return list<CheckItem>
     */
    public static function checkItems(?\DOMElement $chkData, string $ns, string $key, array $fees = []): array
    {
        $out = [];
        foreach (Xml::children($chkData, $ns, 'cd') as $cd) {
            $el = Xml::child($cd, $ns, $key);
            if ($el === null) {
                continue;
            }
            $name = trim($el->textContent);
            $avail = strtolower((string) Xml::attr($el, 'avail'));
            $reason = Xml::text($cd, $ns, 'reason');
            $out[] = new CheckItem($name, $avail === '1' || $avail === 'true', $reason === '' ? null : $reason, $fees[strtolower($name)] ?? null);
        }
        return $out;
    }

    /** @return array<string, FeeQuote> fee-0.7 chkData by lower-case name */
    public static function feeQuotes(?\DOMElement $chkData): array
    {
        $out = [];
        foreach (Xml::children($chkData, Xml::NS_FEE, 'cd') as $cd) {
            $name = Xml::text($cd, Xml::NS_FEE, 'name');
            if ($name === null) {
                continue;
            }
            $fees = [];
            $amounts = [];
            foreach (Xml::children($cd, Xml::NS_FEE, 'fee') as $f) {
                $amount = trim($f->textContent);
                $refundable = strtolower(Xml::attr($f, 'refundable') ?? '1');
                $fees[] = new Fee($amount, Xml::attr($f, 'description'), $refundable === '1' || $refundable === 'true', Xml::attr($f, 'grace-period'));
                $amounts[] = $amount;
            }
            $period = Xml::text($cd, Xml::NS_FEE, 'period');
            $out[strtolower($name)] = new FeeQuote(
                Xml::text($cd, Xml::NS_FEE, 'command') ?? '',
                Xml::text($cd, Xml::NS_FEE, 'currency') ?? '',
                $period !== null && ctype_digit($period) ? (int) $period : null,
                $fees,
                self::sum($amounts),
                Xml::text($cd, Xml::NS_FEE, 'class'),
            );
        }
        return $out;
    }

    /**
     * Decimal strings added exactly (no floats for money).
     *
     * @param list<string> $amounts
     */
    public static function sum(array $amounts): string
    {
        $scale = 0;
        $clean = [];
        foreach ($amounts as $a) {
            if (!preg_match('/^(\d+)(?:\.(\d+))?$/', $a, $m)) {
                continue;
            }
            $clean[] = [$m[1], $m[2] ?? ''];
            $scale = max($scale, strlen($m[2] ?? ''));
        }
        $total = '0';
        foreach ($clean as [$int, $frac]) {
            $total = self::addDigits($total, $int . str_pad($frac, $scale, '0'));
        }
        if ($scale === 0) {
            return $total;
        }
        $total = str_pad($total, $scale + 1, '0', STR_PAD_LEFT);
        return substr($total, 0, -$scale) . '.' . substr($total, -$scale);
    }

    private static function addDigits(string $a, string $b): string
    {
        $out = '';
        $carry = 0;
        for ($i = strlen($a) - 1, $j = strlen($b) - 1; $i >= 0 || $j >= 0 || $carry > 0; $i--, $j--) {
            $d = ($i >= 0 ? (int) $a[$i] : 0) + ($j >= 0 ? (int) $b[$j] : 0) + $carry;
            $out = (string) ($d % 10) . $out;
            $carry = intdiv($d, 10);
        }
        return ltrim($out, '0') === '' ? '0' : ltrim($out, '0');
    }

    /** @return list<string> the s attribute of every status child */
    public static function statuses(?\DOMElement $el, string $ns): array
    {
        $out = [];
        foreach (Xml::children($el, $ns, 'status') as $s) {
            $v = Xml::attr($s, 's');
            if ($v !== null && $v !== '') {
                $out[] = $v;
            }
        }
        return $out;
    }
}
