<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** One name (or contact id) of a check. */
final class CheckItem
{
    /**
     * @param string $name the domain or host name, or the contact id
     * @param ?string $reason why it is not available, when the registry says
     * @param ?FeeQuote $fee the price, when the check asked for fees
     */
    public function __construct(
        public readonly string $name,
        public readonly bool $available,
        public readonly ?string $reason,
        public readonly ?FeeQuote $fee = null,
    ) {
    }
}
