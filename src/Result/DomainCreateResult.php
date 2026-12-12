<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to domain create. */
final class DomainCreateResult extends Result
{
    /**
     * @param Dates $date the UTC days of crDate and exDate
     * @param string $authInfo the auth code the domain was created with (generated when none was given): store it
     * @param ?FeeCharged $fee what the registry charged, when sent with a fee
     */
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly string $uname,
        public readonly ?string $crDate,
        public readonly ?string $exDate,
        public readonly Dates $date,
        public readonly string $authInfo,
        public readonly ?FeeCharged $fee,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['name' => $this->name, 'code' => $this->code, 'exDate' => $this->exDate, 'authInfo' => '***'];
    }
}
