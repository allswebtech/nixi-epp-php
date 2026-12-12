<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** One domain or host name of a check. */
final class CheckItem
{
    /**
     * @param string $uname the name in Unicode (the same as name for a name without xn-- labels)
     * @param ?string $reason why it is not available, when the registry says
     * @param ?FeeInfo $fee the price, when a domain check asked for fees
     */
    public function __construct(
        public readonly string $name,
        public readonly string $uname,
        public readonly bool $available,
        public readonly ?string $reason,
        public readonly ?FeeInfo $fee = null,
    ) {
    }
}
