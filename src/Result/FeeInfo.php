<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The price of one command for one name, from a domain check with a fee (fee-0.7). */
final class FeeInfo
{
    /**
     * @param string $currency as the registry states it (USD unless it says otherwise)
     * @param string $command create, renew, transfer or restore
     * @param ?int $years the period the price is for
     * @param list<FeeItem> $fees
     * @param string $total the sum of the fees as a decimal string
     * @param ?string $class the price class, for example "premium", when given
     */
    public function __construct(
        public readonly string $currency,
        public readonly string $command,
        public readonly ?int $years,
        public readonly array $fees,
        public readonly string $total,
        public readonly ?string $class,
    ) {
    }
}
