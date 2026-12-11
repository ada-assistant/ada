<?php

declare(strict_types=1);

namespace Ada\Cli\Auth;

/**
 * RFC 8628 device authorization response — POST /api/cli/device/code.
 */
final readonly class DeviceCodeResponse
{
    public function __construct(
        public string $deviceCode,
        public string $userCode,
        public string $verificationUri,
        public string $verificationUriComplete,
        public int $expiresIn,
        public int $interval,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['device_code'],
            (string) $data['user_code'],
            (string) $data['verification_uri'],
            (string) $data['verification_uri_complete'],
            (int) $data['expires_in'],
            (int) $data['interval'],
        );
    }
}
