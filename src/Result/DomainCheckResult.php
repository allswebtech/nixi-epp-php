<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to domain check. */
final class DomainCheckResult extends Result
{
    /** @param list<CheckItem> $domains one per name asked, in the registry's order */
    public function __construct(Result $r, public readonly array $domains)
    {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }

    /** Whether $name is available; null when the registry did not answer for it. */
    public function available(string $name): ?bool
    {
        return $this->item($name)?->available;
    }

    public function item(string $name): ?CheckItem
    {
        foreach ($this->domains as $item) {
            if (strcasecmp($item->name, $name) === 0) {
                return $item;
            }
        }
        return null;
    }
}
