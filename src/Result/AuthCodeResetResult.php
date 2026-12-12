<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to domain resetAuthCode(): the new auth code. */
final class AuthCodeResetResult extends Result
{
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly string $authInfo,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['name' => $this->name, 'authInfo' => '***', 'code' => $this->code];
    }
}
