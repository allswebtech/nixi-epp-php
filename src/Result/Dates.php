<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/**
 * The UTC calendar days (YYYY-MM-DD) of a result's dates, next to the full ISO 8601 values.
 * `$info->date->exDate` is what renew() takes as curExpDate. A date the result does not have is null.
 */
final class Dates
{
    public function __construct(
        public readonly ?string $crDate = null,
        public readonly ?string $upDate = null,
        public readonly ?string $exDate = null,
        public readonly ?string $trDate = null,
        public readonly ?string $reDate = null,
        public readonly ?string $acDate = null,
        public readonly ?string $qDate = null,
    ) {
    }
}
