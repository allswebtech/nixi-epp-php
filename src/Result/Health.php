<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Result;

use AllsWeb\NixiEpp\Greeting;

/** The answer to health(): the registry is reachable, the login works, and how long each step took. */
final class Health
{
    /**
     * @param Greeting $greeting the answer to <hello>
     * @param ?float $connectMs TCP + TLS + greeting of the session, in milliseconds
     * @param ?float $loginMs the login command, in milliseconds
     * @param float $helloMs the <hello> round trip, in milliseconds
     */
    public function __construct(
        public readonly Greeting $greeting,
        public readonly ?float $connectMs,
        public readonly ?float $loginMs,
        public readonly float $helloMs,
    ) {
    }
}
