<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** A price from the fee-0.7 extension for one name and one command. */
final class FeeQuote
{
    /**
     * @param string $command create, renew, transfer or restore
     * @param string $currency as the registry states it (USD unless the registry says otherwise)
     * @param ?int $years the period the price is for
     * @param list<Fee> $fees each charge
     * @param string $total the sum of the charges as a decimal string
     * @param ?string $feeClass the price class, for example "premium", when given
     */
    public function __construct(
        public readonly string $command,
        public readonly string $currency,
        public readonly ?int $years,
        public readonly array $fees,
        public readonly string $total,
        public readonly ?string $feeClass,
    ) {
    }
}
