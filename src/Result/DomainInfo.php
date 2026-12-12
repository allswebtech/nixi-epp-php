<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to domain info. Dates are ISO 8601 UTC; expiryDate is the UTC day of exDate. */
final class DomainInfo extends Result
{
    /**
     * @param list<string> $statuses EPP statuses, for example ok, clientTransferProhibited
     * @param array{admin?: list<string>, tech?: list<string>, billing?: list<string>} $contacts contact ids by role
     * @param list<string> $nameservers
     * @param list<string> $hosts host objects below this domain
     * @param ?string $clID the sponsoring registrar
     * @param ?string $expiryDate YYYY-MM-DD, what renew() takes as curExpDate
     * @param ?string $authInfo the auth code; only the sponsoring registrar gets it
     * @param list<DsData> $dsData
     * @param list<string> $rgpStatuses grace period statuses (rgp-1.0), for example redemptionPeriod
     */
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly ?string $roid,
        public readonly array $statuses,
        public readonly ?string $registrant,
        public readonly array $contacts,
        public readonly array $nameservers,
        public readonly array $hosts,
        public readonly ?string $clID,
        public readonly ?string $crID,
        public readonly ?string $crDate,
        public readonly ?string $upID,
        public readonly ?string $upDate,
        public readonly ?string $exDate,
        public readonly ?string $expiryDate,
        public readonly ?string $trDate,
        public readonly ?string $authInfo,
        public readonly array $dsData,
        public readonly array $rgpStatuses,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }

    public function hasStatus(string $status): bool
    {
        return in_array($status, $this->statuses, true);
    }
}
