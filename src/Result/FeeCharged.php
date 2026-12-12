<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** What the registry says it charged, when the command was sent with a fee (fee-0.7). */
final class FeeCharged
{
    /**
     * @param list<FeeItem> $fees
     * @param string $total the fees minus any credits, as a decimal string
     */
    public function __construct(
        public readonly string $currency,
        public readonly array $fees,
        public readonly string $total,
    ) {
    }
}
