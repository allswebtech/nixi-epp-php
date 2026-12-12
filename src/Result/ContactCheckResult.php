<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to contact check. */
final class ContactCheckResult extends Result
{
    /** @param list<ContactCheckItem> $contacts one per id asked */
    public function __construct(Result $r, public readonly array $contacts)
    {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }

    /** Whether the id is free; null when the registry did not answer for it. */
    public function available(string $id): ?bool
    {
        foreach ($this->contacts as $item) {
            if (strcasecmp($item->id, $id) === 0) {
                return $item->available;
            }
        }
        return null;
    }
}
