<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to contact create. */
final class ContactCreateResult extends Result
{
    /** @param string $authInfo the contact's auth code (generated when none was given) */
    public function __construct(
        Result $r,
        public readonly string $id,
        public readonly ?string $crDate,
        public readonly string $authInfo,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
