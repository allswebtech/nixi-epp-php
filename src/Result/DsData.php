<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** One DNSSEC DS record (RFC 5910). */
final class DsData
{
    public function __construct(
        public readonly int $keyTag,
        public readonly int $alg,
        public readonly int $digestType,
        public readonly string $digest,
    ) {
    }

    /** @return array{keyTag: int, alg: int, digestType: int, digest: string} the form domain create and update take */
    public function toArray(): array
    {
        return ['keyTag' => $this->keyTag, 'alg' => $this->alg, 'digestType' => $this->digestType, 'digest' => $this->digest];
    }
}
