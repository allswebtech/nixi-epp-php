<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** One contact id of a contact check. */
final class ContactCheckItem
{
    public function __construct(
        public readonly string $id,
        public readonly bool $available,
        public readonly ?string $reason,
    ) {
    }
}
