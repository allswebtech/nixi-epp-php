<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/**
 * The answer to poll request() or ack(). After request(), code 1300 means the queue is empty
 * (id is null); 1301 means a message is waiting: read it, then ack() its id.
 */
final class PollMessage extends Result
{
    /**
     * @param int $count messages in the queue (after ack: messages left)
     * @param ?string $id the message id to pass to ack()
     * @param ?string $date when the message was queued, ISO 8601 UTC
     * @param ?string $text the message text, for example "Transfer requested"
     * @param ?string $resData the message's data as XML (for example a domain:trnData), auth codes masked
     */
    public function __construct(
        Result $r,
        public readonly int $count,
        public readonly ?string $id,
        public readonly ?string $date,
        public readonly ?string $text,
        public readonly ?string $resData,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
