<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to domain setLock(). */
final class SetLockResult extends Result
{
    /**
     * @param bool $locked whether clientTransferProhibited is set now
     * @param bool $changed false when the domain already was in that state (nothing was sent)
     */
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly bool $locked,
        public readonly bool $changed,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
