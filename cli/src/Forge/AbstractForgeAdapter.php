<?php

declare(strict_types=1);

namespace Ada\Cli\Forge;

/**
 * What both adapters share: decoding, and the caps that keep an answer inside what the server lets
 * a tool result weigh.
 */
abstract readonly class AbstractForgeAdapter implements ForgeAdapterInterface
{
    protected const int PAGE = 100;
    protected const int MAX_BODY_CHARS = 4000;
    protected const int MAX_COMMENT_CHARS = 1500;
    protected const int MAX_COMMENTS = 30;
    protected const int MAX_DIFF_CHARS = 14000;
    protected const int MAX_LOG_CHARS = 12000;

    public function __construct(protected ForgeClientInterface $client, protected Forge $forge)
    {
    }

    public static function for(Forge $forge, ForgeClientInterface $client): ForgeAdapterInterface
    {
        return match ($forge->type) {
            ForgeType::GitHub => new GitHubAdapter($client, $forge),
            ForgeType::GitLab => new GitLabAdapter($client, $forge),
        };
    }

    /**
     * @param array<string, scalar> $query
     *
     * @return array<mixed>
     */
    protected function get(string $path, array $query = []): array
    {
        return self::decode($this->client->request('GET', $path, $query));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     */
    protected function send(string $method, string $path, array $body = []): array
    {
        return self::decode($this->client->request($method, $path, [], $body));
    }

    protected static function clip(mixed $text, int $limit): string
    {
        $text = \is_string($text) ? $text : '';

        return mb_strlen($text) > $limit
            ? mb_substr($text, 0, $limit).\sprintf("\n[truncated: %d more characters]", mb_strlen($text) - $limit)
            : $text;
    }

    protected static function tail(string $text, int $limit): string
    {
        // a log carries the colours and cursor moves of the job's terminal
        $text = (string) preg_replace('/\e\[[0-9;?]*[A-Za-z]|\r/', '', $text);

        return mb_strlen($text) > $limit
            ? \sprintf("[truncated: %d earlier characters]\n", mb_strlen($text) - $limit).mb_substr($text, -$limit)
            : $text;
    }

    protected static function diff(string $diff): string
    {
        return mb_strlen($diff) > self::MAX_DIFF_CHARS
            ? mb_substr($diff, 0, self::MAX_DIFF_CHARS).\sprintf("\n[truncated: %d more characters. Fetch the branch and read the rest with git diff.]", mb_strlen($diff) - self::MAX_DIFF_CHARS)
            : $diff;
    }

    /**
     * The most recent comments, oldest first.
     *
     * @param list<array<string, mixed>> $comments each with a `created_at`
     *
     * @return list<array<string, mixed>>
     */
    protected static function latest(array $comments): array
    {
        usort($comments, static fn (array $a, array $b): int => strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? '')));

        return \array_slice($comments, -self::MAX_COMMENTS);
    }

    /**
     * @return array<mixed>
     */
    private static function decode(string $json): array
    {
        if ('' === trim($json)) {
            return [];
        }

        $data = json_decode($json, true);
        if (!\is_array($data)) {
            throw new ForgeException('The forge answered something that is not JSON.');
        }

        return $data;
    }
}
