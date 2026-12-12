<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to host ensure(). Code and ids are those of the last command sent. */
final class HostEnsureResult extends Result
{
    /**
     * @param list<string> $created hosts this call created (without addresses)
     * @param list<string> $existing hosts that already existed
     */
    public function __construct(
        Result $r,
        public readonly array $created,
        public readonly array $existing,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
