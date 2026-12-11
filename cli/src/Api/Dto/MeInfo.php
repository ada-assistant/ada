<?php

declare(strict_types=1);

namespace Ada\Cli\Api\Dto;

use Ada\Cli\Version;

final readonly class MeInfo
{
    public function __construct(
        public ?string $userName,
        public ?string $userEmail,
        public string $deviceName,
        public string $devicePlatform,
        public ?string $minCliVersion,
        public ?int $contextBudget = null,
        public ?MonthlyUsage $usage = null,
        public ?UploadLimits $uploads = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $user = \is_array($data['user'] ?? null) ? $data['user'] : [];
        $device = \is_array($data['device'] ?? null) ? $data['device'] : [];
        $server = \is_array($data['server'] ?? null) ? $data['server'] : [];

        return new self(
            isset($user['name']) ? (string) $user['name'] : null,
            isset($user['email']) ? (string) $user['email'] : null,
            (string) ($device['name'] ?? ''),
            (string) ($device['platform'] ?? '?'),
            isset($server['min_cli_version']) ? (string) $server['min_cli_version'] : null,
            isset($server['context_budget']) ? (int) $server['context_budget'] : null,
            \is_array($data['usage'] ?? null) ? MonthlyUsage::fromArray($data['usage']) : null,
            \is_array($server['uploads'] ?? null) ? UploadLimits::fromArray($server['uploads']) : null,
        );
    }

    public function userLabel(): string
    {
        foreach ([$this->userName, $this->userEmail] as $label) {
            if (null !== $label && '' !== $label) {
                return $label;
            }
        }

        return '?';
    }

    public function uploadLimits(): UploadLimits
    {
        return $this->uploads ?? UploadLimits::defaults();
    }

    public function isCliOutdated(string $version = Version::TAG): bool
    {
        return Version::isOlderThan($this->minCliVersion, $version);
    }
}
