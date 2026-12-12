<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to host info. */
final class HostInfo extends Result
{
    /**
     * @param list<string> $statuses
     * @param list<string> $addresses IPv4 and IPv6 glue addresses
     */
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly ?string $roid,
        public readonly array $statuses,
        public readonly array $addresses,
        public readonly ?string $clID,
        public readonly ?string $crID,
        public readonly ?string $crDate,
        public readonly ?string $upID,
        public readonly ?string $upDate,
        public readonly ?string $trDate,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }
}
