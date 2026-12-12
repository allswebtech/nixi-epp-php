<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Command;

use AllsWeb\NixiEpp\Internal\Mask;
use AllsWeb\NixiEpp\Internal\Parse;
use AllsWeb\NixiEpp\Internal\Session;
use AllsWeb\NixiEpp\Internal\Validate;
use AllsWeb\NixiEpp\Internal\Xml;
use AllsWeb\NixiEpp\Result\PollAckResult;
use AllsWeb\NixiEpp\Result\PollResult;

/**
 * The registry's message queue (transfers, deletions, renewals of your domains).
 * Use it as $client->poll: request() the oldest message, handle it, then ack() its id.
 */
final class PollCommands
{
    /** @internal */
    public function __construct(private readonly Session $session)
    {
    }

    /** The oldest message, or code 1300 with id null when the queue is empty. */
    public function request(): PollResult
    {
        $res = $this->session->run('poll:request', '<poll op="req"/>');
        $data = null;
        $el = Xml::firstElement($res->resData);
        if ($el !== null && $el->ownerDocument !== null) {
            $xml = $el->ownerDocument->saveXML($el);
            $data = $xml === false ? null : Mask::xml($xml);
        }
        $trn = $res->data(Xml::NS_DOMAIN, 'trnData');
        return new PollResult(
            $res->result(),
            $res->queueCount ?? 0,
            $res->queueId,
            $res->queueDate,
            Parse::dates(['qDate' => $res->queueDate]),
            $res->queueMessage,
            $trn !== null ? Parse::transferData($trn, '') : null,
            $data,
        );
    }

    /** Removes the message from the queue. */
    public function ack(string $id): PollAckResult
    {
        $id = Validate::messageId($id);
        $res = $this->session->run('poll:ack', '<poll op="ack" msgID="' . Xml::esc($id) . '"/>');
        return new PollAckResult($res->result(), $res->queueCount ?? 0, $res->queueId);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['session' => $this->session];
    }
}
