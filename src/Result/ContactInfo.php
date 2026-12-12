<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to contact info. The postal fields come from the international (int) address, else the local one. */
final class ContactInfo extends Result
{
    /**
     * @param list<string> $statuses
     * @param list<string> $street 1 to 3 lines
     * @param Dates $date the UTC days of crDate, upDate and trDate
     * @param ?string $authInfo only the sponsoring registrar gets it
     */
    public function __construct(
        Result $r,
        public readonly string $id,
        public readonly ?string $roid,
        public readonly array $statuses,
        public readonly ?string $name,
        public readonly ?string $org,
        public readonly array $street,
        public readonly ?string $city,
        public readonly ?string $sp,
        public readonly ?string $pc,
        public readonly ?string $cc,
        public readonly ?string $voice,
        public readonly ?string $fax,
        public readonly ?string $email,
        public readonly ?string $clID,
        public readonly ?string $crID,
        public readonly ?string $upID,
        public readonly ?string $crDate,
        public readonly ?string $upDate,
        public readonly ?string $trDate,
        public readonly Dates $date,
        public readonly ?string $authInfo,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }

    /** @return array<mixed> */
    public function __debugInfo(): array
    {
        $out = get_object_vars($this);
        $out['authInfo'] = $this->authInfo === null ? null : '***';
        return $out;
    }
}
