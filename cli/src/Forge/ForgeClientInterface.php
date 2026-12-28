<?php

declare(strict_types=1);

namespace Ada\Cli\Forge;

interface ForgeClientInterface
{
    /**
     * One request to the REST API of the forge, authenticated as the user. Returns the raw body.
     *
     * @param array<string, scalar>     $query
     * @param array<string, mixed>|null $body  sent as JSON
     *
     * @throws ForgeException
     */
    public function request(string $method, string $path, array $query = [], ?array $body = null, ?string $accept = null): string;
}
