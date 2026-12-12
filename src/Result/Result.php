<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

/**
 * What every command returns: the registry's result code and message and both transaction ids.
 * Commands with data return a subclass.
 */
class Result
{
    /** True when the registry accepted the command but will finish it later (EPP 1001). */
    public readonly bool $pending;

    /**
     * @param int $code EPP result code (1000 = done, 1001 = pending, 1300/1301 = poll)
     * @param string $message the registry's text for the code
     * @param ?string $clTRID the id this library sent with the command
     * @param ?string $svTRID the registry's id for the command (quote it to registry support)
     */
    public function __construct(
        public readonly int $code,
        public readonly string $message,
        public readonly ?string $clTRID,
        public readonly ?string $svTRID,
    ) {
        $this->pending = $code === 1001;
    }
}
