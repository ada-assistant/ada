<?php

declare(strict_types=1);

namespace Ada\Cli\Auth;

/**
 * ADA_TOKEN / ADA_SERVER take priority over the stored file — the escape hatch for scripts and CI,
 * mirroring `gh`'s GH_TOKEN.
 */
final class CredentialsResolver
{
    public function __construct(
        private readonly CredentialStore $store,
    ) {
    }

    public function resolve(): ?Credentials
    {
        $envToken = getenv('ADA_TOKEN');
        if (!\is_string($envToken) || '' === $envToken) {
            return $this->store->load();
        }

        $stored = $this->store->load();
        $envServer = getenv('ADA_SERVER');
        $server = \is_string($envServer) && '' !== $envServer ? $envServer : $stored?->server;

        if (null === $server || '' === $server) {
            throw new \RuntimeException('ADA_TOKEN is set but no server is known — pass ADA_SERVER too.');
        }

        return new Credentials($server, $stored->devicePublicId ?? '', $stored->slug ?? '', $envToken);
    }
}
