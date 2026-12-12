<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to host update and delete. */
final class HostActionResult extends Result
{
    public function __construct(
        Result $r,
        public readonly string $name,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
