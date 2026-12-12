<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Command;

use AllsWeb\NixiEpp\Internal\Mask;
use AllsWeb\NixiEpp\Internal\Response;
use AllsWeb\NixiEpp\Internal\Session;
use AllsWeb\NixiEpp\Internal\Validate;
use AllsWeb\NixiEpp\Internal\Xml;
use AllsWeb\NixiEpp\Result\PollMessage;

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
    public function request(): PollMessage
    {
        return self::message($this->session->run('poll:request', '<poll op="req"/>'));
    }

    /** Removes the message from the queue. */
    public function ack(string $id): PollMessage
    {
        $id = Validate::messageId($id);
        return self::message($this->session->run('poll:ack', '<poll op="ack" msgID="' . Xml::esc($id) . '"/>'));
    }

    private static function message(Response $res): PollMessage
    {
        $data = null;
        $el = Xml::firstElement($res->resData);
        if ($el !== null && $el->ownerDocument !== null) {
            $xml = $el->ownerDocument->saveXML($el);
            $data = $xml === false ? null : Mask::xml($xml);
        }
        return new PollMessage($res->result(), $res->queueCount ?? 0, $res->queueId, $res->queueDate, $res->queueMessage, $data);
    }
}
