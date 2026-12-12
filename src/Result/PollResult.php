<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/**
 * The answer to poll request(). Code 1300 means the queue is empty (id is null); 1301 means a
 * message is waiting: handle it, then ack() its id.
 */
final class PollResult extends Result
{
    /**
     * @param int $count messages in the queue (0 when empty)
     * @param ?string $id the message id to pass to ack()
     * @param ?string $qDate when the message was queued, ISO 8601 UTC
     * @param ?string $text the message's own text (`message` is the result's text)
     * @param ?TransferData $transfer the transfer, when the message is about one
     * @param ?string $resData the message's data as XML, auth codes masked
     */
    public function __construct(
        Result $r,
        public readonly int $count,
        public readonly ?string $id,
        public readonly ?string $qDate,
        public readonly Dates $date,
        public readonly ?string $text,
        public readonly ?TransferData $transfer,
        public readonly ?string $resData,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
