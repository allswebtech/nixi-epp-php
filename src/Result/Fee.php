<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** One charge of a FeeQuote. Amounts are decimal strings, never floats. */
final class Fee
{
    /** @param ?string $gracePeriod ISO 8601 duration, for example P5D */
    public function __construct(
        public readonly string $amount,
        public readonly ?string $description,
        public readonly bool $refundable,
        public readonly ?string $gracePeriod,
    ) {
    }
}
