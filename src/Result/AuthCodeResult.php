<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/** The answer to domain getAuthCode(). */
final class AuthCodeResult extends Result
{
    /**
     * @param ?string $authInfo null when you do not sponsor the domain or the registry returned none: then call resetAuthCode()
     * @param bool $sponsored whether this registrar sponsors the domain
     */
    public function __construct(
        Result $r,
        public readonly string $name,
        public readonly ?string $authInfo,
        public readonly bool $sponsored,
    ) {
        parent::__construct($r->code, $r->message, $r->clTRID, $r->svTRID);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['name' => $this->name, 'authInfo' => $this->authInfo === null ? null : '***', 'sponsored' => $this->sponsored];
    }
}
