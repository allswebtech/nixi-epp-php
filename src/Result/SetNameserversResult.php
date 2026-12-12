<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to domain setNameservers(). Code and ids are those of the last command sent. */
final class SetNameserversResult extends Result
{
    /**
     * @param list<string> $added name servers added to the domain
     * @param list<string> $removed name servers removed from it
     * @param list<string> $hostsCreated host objects that did not exist and were created first
     */
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly string $uname,
        public readonly array $added,
        public readonly array $removed,
        public readonly array $hostsCreated,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }

    /** True when the domain's name servers were changed. */
    public function changed(): bool
    {
        return $this->added !== [] || $this->removed !== [];
    }
}
