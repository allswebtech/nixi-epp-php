<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Internal;

use AllsWeb\NixiEpp\Result\CheckItem;
use AllsWeb\NixiEpp\Result\ContactCheckItem;
use AllsWeb\NixiEpp\Result\Dates as Days;
use AllsWeb\NixiEpp\Result\FeeCharged;
use AllsWeb\NixiEpp\Result\FeeInfo;
use AllsWeb\NixiEpp\Result\FeeItem;
use AllsWeb\NixiEpp\Result\TransferData;

/**
 * Shared pieces of answer parsing.
 *
 * @internal
 */
final class Parse
{
    /**
     * The object name to report: the one the registry echoed when it is a plain LDH name, else the
     * one that was asked. The registry has been seen to echo a U-label as UTF-8 read as Latin-1, so
     * an echoed name is never taken on trust.
     */
    public static function echoedName(?string $echoed, string $asked): string
    {
        $e = strtolower(rtrim(trim((string) $echoed), '.'));
        return preg_match('/^[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?$/', $e) === 1 && strcasecmp($e, $asked) === 0 ? $e : $asked;
    }

    /**
     * The <cd> items of a domain or host chkData.
     *
     * @param array<string, FeeInfo> $fees by lower-case name
     * @return list<CheckItem>
     */
    public static function checkItems(?\DOMElement $chkData, string $ns, array $fees = []): array
    {
        $out = [];
        foreach (Xml::children($chkData, $ns, 'cd') as $cd) {
            $el = Xml::child($cd, $ns, 'name');
            if ($el !== null) {
                $name = strtolower(trim($el->textContent));
                $out[] = new CheckItem($name, Validate::unicode($name), self::avail($el), self::reason($cd, $ns), $fees[$name] ?? null);
            }
        }
        return $out;
    }

    /** @return list<ContactCheckItem> */
    public static function contactItems(?\DOMElement $chkData): array
    {
        $out = [];
        foreach (Xml::children($chkData, Xml::NS_CONTACT, 'cd') as $cd) {
            $el = Xml::child($cd, Xml::NS_CONTACT, 'id');
            if ($el !== null) {
                $out[] = new ContactCheckItem(trim($el->textContent), self::avail($el), self::reason($cd, Xml::NS_CONTACT));
            }
        }
        return $out;
    }

    private static function avail(\DOMElement $el): bool
    {
        $a = strtolower((string) Xml::attr($el, 'avail'));
        return $a === '1' || $a === 'true';
    }

    private static function reason(\DOMElement $cd, string $ns): ?string
    {
        $r = Xml::text($cd, $ns, 'reason');
        return $r === null || $r === '' ? null : $r;
    }

    /** @return list<FeeItem> */
    private static function feeItems(\DOMElement $el): array
    {
        $out = [];
        foreach (Xml::children($el, Xml::NS_FEE, 'fee') as $f) {
            $r = Xml::attr($f, 'refundable');
            $out[] = new FeeItem(
                trim($f->textContent),
                Xml::attr($f, 'description'),
                $r === null ? null : ($r === '1' || strtolower($r) === 'true'),
                Xml::attr($f, 'grace-period'),
                Xml::attr($f, 'applied'),
            );
        }
        return $out;
    }

    /** @return array<string, FeeInfo> fee-0.7 chkData by lower-case name */
    public static function feeInfos(?\DOMElement $chkData): array
    {
        $out = [];
        foreach (Xml::children($chkData, Xml::NS_FEE, 'cd') as $cd) {
            $name = Xml::text($cd, Xml::NS_FEE, 'name');
            if ($name === null) {
                continue;
            }
            $fees = self::feeItems($cd);
            $period = Xml::text($cd, Xml::NS_FEE, 'period');
            $out[strtolower($name)] = new FeeInfo(
                Xml::text($cd, Xml::NS_FEE, 'currency') ?? '',
                Xml::text($cd, Xml::NS_FEE, 'command') ?? '',
                $period !== null && preg_match('/^[0-9]+$/', $period) === 1 ? (int) $period : null,
                $fees,
                self::sum(array_map(static fn (FeeItem $f): string => $f->amount, $fees)),
                Xml::text($cd, Xml::NS_FEE, 'class'),
            );
        }
        return $out;
    }

    /** The fee-0.7 creData, renData, trnData or updData of an answer, or null. */
    public static function feeCharged(Response $res, string $element): ?FeeCharged
    {
        $el = $res->ext(Xml::NS_FEE, $element);
        if ($el === null) {
            return null;
        }
        $fees = self::feeItems($el);
        $amounts = array_map(static fn (FeeItem $f): string => $f->amount, $fees);
        foreach (Xml::children($el, Xml::NS_FEE, 'credit') as $c) {
            $amounts[] = trim($c->textContent);
        }
        return new FeeCharged(Xml::text($el, Xml::NS_FEE, 'currency') ?? '', $fees, self::sum($amounts));
    }

    /**
     * Decimal strings added exactly (no floats for money); credits are negative.
     *
     * @param list<string> $amounts
     */
    public static function sum(array $amounts): string
    {
        $parsed = [];
        $scale = 0;
        foreach ($amounts as $a) {
            if (!preg_match('/^([+-]?)(\d{1,12})(?:\.(\d{1,6}))?$/', trim($a), $m)) {
                continue;
            }
            $parsed[] = [$m[1] === '-' ? -1 : 1, $m[2], $m[3] ?? ''];
            $scale = max($scale, strlen($m[3] ?? ''));
        }
        $total = 0;
        foreach ($parsed as [$sign, $int, $frac]) {
            $total += $sign * (int) ($int . str_pad($frac, $scale, '0'));
        }
        $neg = $total < 0;
        $digits = str_pad((string) abs($total), $scale + 1, '0', STR_PAD_LEFT);
        $out = $scale === 0 ? $digits : substr($digits, 0, -$scale) . '.' . substr($digits, -$scale);
        return ($neg ? '-' : '') . $out;
    }

    /** @return list<string> the s attribute of every status child */
    public static function statuses(?\DOMElement $el, string $ns, string $local = 'status'): array
    {
        $out = [];
        foreach (Xml::children($el, $ns, $local) as $s) {
            $v = Xml::attr($s, 's');
            if ($v !== null && $v !== '') {
                $out[] = $v;
            }
        }
        return $out;
    }

    /**
     * The UTC days of ISO 8601 dates.
     *
     * @param array<string, ?string> $iso
     */
    public static function dates(array $iso): Days
    {
        $day = static fn (string $k): ?string => isset($iso[$k]) ? substr($iso[$k], 0, 10) : null;
        return new Days($day('crDate'), $day('upDate'), $day('exDate'), $day('trDate'), $day('reDate'), $day('acDate'), $day('qDate'));
    }

    /** A domain:trnData (in a transfer answer or a poll message). */
    public static function transferData(?\DOMElement $t, string $fallbackName): TransferData
    {
        $ns = Xml::NS_DOMAIN;
        $reDate = Dates::iso(Xml::text($t, $ns, 'reDate'));
        $acDate = Dates::iso(Xml::text($t, $ns, 'acDate'));
        $exDate = Dates::iso(Xml::text($t, $ns, 'exDate'));
        return new TransferData(
            // A poll message has no asked name: there the echoed one is all there is.
            $fallbackName !== '' ? self::echoedName(Xml::text($t, $ns, 'name'), $fallbackName) : strtolower(trim((string) Xml::text($t, $ns, 'name'))),
            Xml::text($t, $ns, 'trStatus'),
            Xml::text($t, $ns, 'reID'),
            $reDate,
            Xml::text($t, $ns, 'acID'),
            $acDate,
            $exDate,
            self::dates(['reDate' => $reDate, 'acDate' => $acDate, 'exDate' => $exDate]),
        );
    }
}
