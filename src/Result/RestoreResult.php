<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to domain restore (the RGP restore request). */
final class RestoreResult extends Result
{
    /**
     * @param list<string> $rgpStatuses the grace period statuses after the request, for example pendingRestore
     * @param ?FeeCharged $fee what the registry charged, when sent with a fee
     */
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly string $uname,
        public readonly array $rgpStatuses,
        public readonly ?FeeCharged $fee,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
