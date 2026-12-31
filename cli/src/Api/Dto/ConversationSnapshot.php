<?php

declare(strict_types=1);

namespace Ada\Cli\Api\Dto;

/**
 * The shared shape of `POST /api/cli/conversations` and `GET /api/cli/conversations/{uuid}` — the
 * start response carries no history yet, the show response carries the full replay.
 */
final readonly class ConversationSnapshot
{
    /**
     * @param list<ConversationMessage> $messages
     * @param list<PendingApproval>     $pendingApprovals
     * @param list<string>              $mercureTopics
     */
    public function __construct(
        public string $uuid,
        public int $id,
        public ?string $title,
        public ?string $model,
        public ?string $reasoning,
        public string $privacy,
        public string $mercureJwt,
        public array $mercureTopics,
        public array $messages,
        public array $pendingApprovals,
        public bool $awaitingReply = false,
        public ?int $contextTokens = null,
        // another live ada process holds this conversation's tools
        public bool $openElsewhere = false,
        // the hash of the folder it was started in, null when the server does not say
        public ?string $workspace = null,
        // whether the web app lists and reads it: only once its owner shared it from a terminal
        public bool $webVisible = false,
    ) {
    }

    public function isPublic(): bool
    {
        return 'public' === $this->privacy;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromStartResponse(array $data): self
    {
        return new self(
            (string) $data['uuid'],
            (int) $data['id'],
            null,
            isset($data['model']) ? (string) $data['model'] : null,
            isset($data['reasoning']) ? (string) $data['reasoning'] : null,
            (string) ($data['privacy'] ?? 'public'),
            (string) $data['mercure']['jwt'],
            self::topicsFrom($data),
            [],
            [],
            true,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromShowResponse(array $data): self
    {
        $messages = \is_array($data['messages'] ?? null) ? $data['messages'] : [];
        $approvals = \is_array($data['pending_approvals'] ?? null) ? $data['pending_approvals'] : [];

        return new self(
            (string) $data['uuid'],
            (int) $data['id'],
            isset($data['title']) ? (string) $data['title'] : null,
            isset($data['model']) ? (string) $data['model'] : null,
            isset($data['reasoning']) ? (string) $data['reasoning'] : null,
            (string) ($data['privacy'] ?? 'public'),
            (string) $data['mercure']['jwt'],
            self::topicsFrom($data),
            array_map(ConversationMessage::fromArray(...), $messages),
            array_map(PendingApproval::fromArray(...), $approvals),
            (bool) ($data['awaiting_reply'] ?? false),
            isset($data['context_tokens']) ? (int) $data['context_tokens'] : null,
            (bool) ($data['open_elsewhere'] ?? false),
            isset($data['workspace']) ? (string) $data['workspace'] : null,
            (bool) ($data['web_visible'] ?? false),
        );
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private static function topicsFrom(array $data): array
    {
        $topics = \is_array($data['mercure']['topics'] ?? null) ? $data['mercure']['topics'] : [];

        return array_map(strval(...), $topics);
    }
}
