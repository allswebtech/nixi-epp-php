<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** One charge of a fee (fee-0.7). Amounts are decimal strings, never floats. */
final class FeeItem
{
    /**
     * @param ?bool $refundable null when the registry did not say
     * @param ?string $gracePeriod ISO 8601 duration, for example P5D
     * @param ?string $applied immediate or delayed, when given
     */
    public function __construct(
        public readonly string $amount,
        public readonly ?string $description,
        public readonly ?bool $refundable,
        public readonly ?string $gracePeriod,
        public readonly ?string $applied,
    ) {
    }
}
