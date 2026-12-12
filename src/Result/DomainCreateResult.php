<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to domain create. */
final class DomainCreateResult extends Result
{
    /**
     * @param ?string $expiryDate YYYY-MM-DD (UTC day of exDate)
     * @param string $authInfo the auth code the domain was created with (generated when none was given): store it
     */
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly ?string $crDate,
        public readonly ?string $exDate,
        public readonly ?string $expiryDate,
        public readonly string $authInfo,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
