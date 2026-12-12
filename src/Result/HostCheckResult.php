<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to host check: available means no host object of that name exists yet. */
final class HostCheckResult extends Result
{
    /** @param list<CheckItem> $hosts one per name asked */
    public function __construct(Result $r, public readonly array $hosts)
    {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }

    /** Whether no host of that name exists; null when the registry did not answer for it. */
    public function available(string $name): ?bool
    {
        foreach ($this->hosts as $item) {
            if (strcasecmp($item->name, $name) === 0) {
                return $item->available;
            }
        }
        return null;
    }
}
