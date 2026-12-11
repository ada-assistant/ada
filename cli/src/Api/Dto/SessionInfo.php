<?php

declare(strict_types=1);

namespace Ada\Cli\Api\Dto;

/**
 * Response of `POST /api/cli/session` (App\Controller\Api\CliSessionController::announce()).
 */
final readonly class SessionInfo
{
    /**
     * @param list<string> $mercureTopics
     */
    public function __construct(
        public string $mercureHubUrl,
        public string $mercureJwt,
        public array $mercureTopics,
        public string $devicePublicId,
        public string $deviceSlug,
        public ?string $minCliVersion,
        // null from a server that predates sessions
        public ?string $sessionId = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $topics = \is_array($data['mercure']['topics'] ?? null) ? $data['mercure']['topics'] : [];

        return new self(
            (string) $data['mercure']['hub_url'],
            (string) $data['mercure']['jwt'],
            array_map(strval(...), $topics),
            (string) $data['device']['public_id'],
            (string) $data['device']['slug'],
            isset($data['server']['min_cli_version']) ? (string) $data['server']['min_cli_version'] : null,
            isset($data['session']['id']) ? (string) $data['session']['id'] : null,
        );
    }
}
