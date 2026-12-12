<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to domain getAuthCode() or resetAuthCode(). */
final class AuthCodeResult extends Result
{
    /** @param ?string $authCode null when the registry did not return one: call resetAuthCode() */
    public function __construct(Result $r, public readonly string $name, public readonly ?string $authCode)
    {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['name' => $this->name, 'authCode' => $this->authCode === null ? null : '***', 'code' => $this->code];
    }
}
