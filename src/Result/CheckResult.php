<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to domain, contact or host check. */
final class CheckResult extends Result
{
    /** @param list<CheckItem> $items one per name (or contact id) asked, in the registry's order */
    public function __construct(Result $r, public readonly array $items)
    {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }

    /** Whether $name is available; null when the registry did not answer for it. */
    public function available(string $name): ?bool
    {
        $item = $this->item($name);
        return $item?->available;
    }

    public function item(string $name): ?CheckItem
    {
        foreach ($this->items as $item) {
            if (strcasecmp($item->name, $name) === 0) {
                return $item;
            }
        }
        return null;
    }
}
