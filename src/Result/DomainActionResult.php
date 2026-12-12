<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to domain update, delete and restoreReport. */
final class DomainActionResult extends Result
{
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly string $uname,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
