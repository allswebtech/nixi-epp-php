<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to a domain transfer request, query, approve, reject or cancel. */
final class TransferResult extends Result
{
    /**
     * @param ?string $trStatus pending, clientApproved, clientCancelled, clientRejected, serverApproved or serverCancelled
     * @param ?string $reID the registrar that asked for the transfer
     * @param ?string $acID the registrar that must act on it
     * @param ?FeeCharged $fee what the registry charged, when sent with a fee
     */
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly string $uname,
        public readonly ?string $trStatus,
        public readonly ?string $reID,
        public readonly ?string $reDate,
        public readonly ?string $acID,
        public readonly ?string $acDate,
        public readonly ?string $exDate,
        public readonly Dates $date,
        public readonly ?FeeCharged $fee,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
