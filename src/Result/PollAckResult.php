<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to poll ack(). */
final class PollAckResult extends Result
{
    /**
     * @param int $count messages left in the queue
     * @param ?string $id the next message's id, when the registry gives it
     */
    public function __construct(
        Result $r,
        public readonly int $count,
        public readonly ?string $id,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
