<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp;

/** The registry's <greeting>: who it is and what it offers. */
final class Greeting
{
    /**
     * @param string $serverId svID, for example "nixi EPP Server - prod"
     * @param ?string $serverDate svDate, ISO 8601 UTC
     * @param list<string> $objURIs object namespaces offered (domain, contact, host)
     * @param list<string> $extURIs extension namespaces offered (secDNS-1.1, rgp-1.0, fee-0.7, ...)
     */
    public function __construct(
        public readonly string $serverId,
        public readonly ?string $serverDate,
        public readonly array $objURIs,
        public readonly array $extURIs,
    ) {
    }

    /** True when the registry offers this extension namespace. */
    public function offers(string $uri): bool
    {
        return in_array($uri, $this->extURIs, true) || in_array($uri, $this->objURIs, true);
    }
}
