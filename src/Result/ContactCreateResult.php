<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to contact create. */
final class ContactCreateResult extends Result
{
    /**
     * @param string $id the contact id (generated from contactIdPrefix when none was given)
     * @param string $authInfo the contact's auth code (generated when none was given)
     */
    public function __construct(
        Result $r,
        public readonly string $id,
        public readonly ?string $crDate,
        public readonly Dates $date,
        public readonly string $authInfo,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'code' => $this->code, 'crDate' => $this->crDate, 'authInfo' => '***'];
    }
}
