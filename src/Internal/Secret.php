<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Internal;

/**
 * A password, passphrase, private key or auth code. The value lives outside the object (in a weak
 * map), so print_r(), var_dump(), var_export(), a cast to array or a stack trace show only "***".
 * reveal() is called where the value goes into XML or into the TLS options, nowhere else.
 *
 * @internal
 */
final class Secret
{
    /** @var \WeakMap<Secret, string>|null */
    private static ?\WeakMap $values = null;

    private function __construct()
    {
    }

    public static function of(#[\SensitiveParameter] string $value): self
    {
        $s = new self();
        self::$values ??= new \WeakMap();
        self::$values[$s] = $value;
        return $s;
    }

    public function reveal(): string
    {
        return self::$values[$this] ?? '';
    }

    /** Compares without leaking the value through timing. */
    public function equals(#[\SensitiveParameter] string $other): bool
    {
        return hash_equals($this->reveal(), $other);
    }

    public function __toString(): string
    {
        return '***';
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['value' => '***'];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('a secret cannot be serialized');
    }

    public function __clone()
    {
        throw new \LogicException('a secret cannot be cloned');
    }
}
