<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The transfer a poll message is about (a domain:trnData). */
final class TransferData
{
    /** @param ?string $trStatus pending, clientApproved, clientCancelled, clientRejected, serverApproved or serverCancelled */
    public function __construct(
        public readonly string $name,
        public readonly ?string $trStatus,
        public readonly ?string $reID,
        public readonly ?string $reDate,
        public readonly ?string $acID,
        public readonly ?string $acDate,
        public readonly ?string $exDate,
        public readonly Dates $date,
    ) {
    }
}
