<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to domain setContacts(). */
final class SetContactsResult extends Result
{
    /**
     * @param list<string> $changed the roles that changed (registrant, admin, tech, billing); empty when nothing was sent
     */
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly array $changed,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
