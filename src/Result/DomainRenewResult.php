<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to domain renew. */
final class DomainRenewResult extends Result
{
    /** @param ?string $expiryDate YYYY-MM-DD (UTC day of the new exDate) */
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly ?string $exDate,
        public readonly ?string $expiryDate,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
