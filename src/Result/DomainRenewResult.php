<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to domain renew. */
final class DomainRenewResult extends Result
{
    /**
     * @param Dates $date the UTC day of exDate
     * @param ?FeeCharged $fee what the registry charged, when sent with a fee
     */
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly string $uname,
        public readonly ?string $exDate,
        public readonly Dates $date,
        public readonly ?FeeCharged $fee,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
