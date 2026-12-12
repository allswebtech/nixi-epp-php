<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to contact update and delete. */
final class ContactActionResult extends Result
{
    public function __construct(
        Result $r,
        public readonly string $id,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
