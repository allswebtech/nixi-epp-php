<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to host setAddresses(). */
final class SetAddressesResult extends Result
{
    /**
     * @param list<string> $added addresses added
     * @param list<string> $removed addresses removed
     */
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly array $added,
        public readonly array $removed,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
