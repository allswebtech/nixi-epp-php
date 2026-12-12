<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to domain info. Dates are ISO 8601 UTC; `date` holds their UTC days. */
final class DomainInfo extends Result
{
    /**
     * @param list<string> $statuses EPP statuses, for example ok, clientTransferProhibited
     * @param list<string> $rgpStatuses grace period statuses (rgp-1.0), for example redemptionPeriod
     * @param string $uname the name in Unicode (the same as name for a name without xn-- labels)
     * @param ?string $idnTable the IDN table the registry holds for the name (idn-1.0), when it says
     * @param array{admin?: string, tech?: string, billing?: string} $contacts the first contact of each role
     * @param list<array{type: string, id: string}> $contactList every contact of every role, in the
     *        registry's order (a role can hold more than one)
     * @param list<string> $nameservers
     * @param list<string> $hosts host objects below this domain
     * @param ?string $clID the sponsoring registrar
     * @param bool $sponsored whether this registrar (clientId) sponsors the domain
     * @param Dates $date the UTC days of crDate, upDate, exDate and trDate; date->exDate is what renew() takes
     * @param ?string $authInfo the auth code; only the sponsoring registrar gets it
     * @param list<DsData> $dsData
     */
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly string $uname,
        public readonly ?string $idnTable,
        public readonly ?string $roid,
        public readonly array $statuses,
        public readonly array $rgpStatuses,
        public readonly ?string $registrant,
        public readonly array $contacts,
        public readonly array $contactList,
        public readonly array $nameservers,
        public readonly array $hosts,
        public readonly ?string $clID,
        public readonly bool $sponsored,
        public readonly ?string $crID,
        public readonly ?string $upID,
        public readonly ?string $crDate,
        public readonly ?string $upDate,
        public readonly ?string $exDate,
        public readonly ?string $trDate,
        public readonly Dates $date,
        public readonly ?string $authInfo,
        public readonly array $dsData,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }

    public function hasStatus(string $status): bool
    {
        return in_array($status, $this->statuses, true);
    }

    /** @return array<mixed> */
    public function __debugInfo(): array
    {
        $out = get_object_vars($this);
        $out['authInfo'] = $this->authInfo === null ? null : '***';
        return $out;
    }
}
