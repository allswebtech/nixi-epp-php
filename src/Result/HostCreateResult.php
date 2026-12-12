<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to host create. */
final class HostCreateResult extends Result
{
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly ?string $crDate,
        public readonly Dates $date,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
