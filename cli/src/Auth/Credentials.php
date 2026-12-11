<?php

declare(strict_types=1);

namespace Ada\Cli\Auth;

/**
 * A device's stored credentials — one server, one device, one bearer token.
 */
final readonly class Credentials
{
    public function __construct(
        public string $server,
        public string $devicePublicId,
        public string $slug,
        public string $token,
    ) {
    }

    /**
     * @return array{server: string, device_public_id: string, slug: string, token: string}
     */
    public function toArray(): array
    {
        return [
            'server' => $this->server,
            'device_public_id' => $this->devicePublicId,
            'slug' => $this->slug,
            'token' => $this->token,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['server'] ?? ''),
            (string) ($data['device_public_id'] ?? ''),
            (string) ($data['slug'] ?? ''),
            (string) ($data['token'] ?? ''),
        );
    }
}
