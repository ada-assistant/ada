<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Ai\Streaming;

use App\Ai\Subagent\DelegationSlot;
use App\Enum\ArtifactType;
use App\Enum\MediaKind;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The tool calls of the turn in progress, filled from the toolbox events (App\EventListener\
 * TurnStepListener) and drained by AssistantStreamer. Inactive until begin() is called, so a
 * toolbox used outside a chat turn records nothing. Request-scoped: reset between two Messenger
 * messages.
 *
 * A call made by a sub-task (delegate_task) is a child of the delegation's own step, one level deep.
 * A stretch of the model's thinking is a step too, with its times only: never a word of it.
 *
 * @phpstan-type Call array{tool: string, detail: string|null, started_at: string, ended_at: string|null, ok: bool|null, sources?: list<array{type: string, id: int}>, media?: list<array{id: string, kind: string, filename?: string, size?: int}>, hosts?: list<string>, artifact?: array{id: string, version: int, type: string, title: string}, arguments?: list<array{name: string, value: string|null}>}
 * @phpstan-type Step array{tool: string, detail: string|null, started_at: string, ended_at: string|null, ok: bool|null, sources?: list<array{type: string, id: int}>, media?: list<array{id: string, kind: string, filename?: string, size?: int}>, hosts?: list<string>, artifact?: array{id: string, version: int, type: string, title: string}, arguments?: list<array{name: string, value: string|null}>, children?: list<Call>}
 */
class TurnStepCollector implements ResetInterface
{
    public const string REASONING = 'reasoning';

    private const int MAX_HOSTS = 8;

    private ?int $userId = null;
    private ?int $conversationId = null;
    private ?string $streamId = null;

    /** @var list<Step> */
    private array $steps = [];

    /** @var array<int, int> the step of each delegation running beside others, by its slot */
    private array $delegations = [];

    public function __construct(private readonly ClockInterface $clock, private readonly ?DelegationSlot $slot = null)
    {
    }

    /**
     * @param list<Step> $earlier what the turn already showed before it stopped on an approval: it goes on under the same list
     */
    public function begin(int $userId, int $conversationId, string $streamId, array $earlier = []): void
    {
        $this->delegations = [];
        $this->steps = $earlier;
        $this->userId = $userId;
        $this->conversationId = $conversationId;
        $this->streamId = $streamId;
    }

    public function isActive(): bool
    {
        return null !== $this->streamId;
    }

    public function userId(): ?int
    {
        return $this->userId;
    }

    public function conversationId(): ?int
    {
        return $this->conversationId;
    }

    public function streamId(): ?string
    {
        return $this->streamId;
    }

    /**
     * @param bool                                          $nested    the call is a sub-task's: it goes under the delegation still open, when there is one
     * @param list<array{name: string, value: string|null}> $arguments what the call was given, as StepDetailSummarizer::arguments() words it
     */
    public function open(string $tool, ?string $detail, bool $nested = false, array $arguments = []): void
    {
        // the call would otherwise go under the thinking that led to it
        $this->closeReasoning();

        $call = [
            'tool' => $tool,
            'detail' => $detail,
            'started_at' => $this->clock->now()->format(\DATE_ATOM),
            'ended_at' => null,
            'ok' => null,
        ];
        if ([] !== $arguments) {
            $call['arguments'] = $arguments;
        }

        $parent = $nested ? $this->openStep() : null;
        if (null === $parent) {
            $this->steps[] = $call;
            if (!$nested && null !== ($slot = $this->slot?->current())) {
                $this->delegations[$slot] = array_key_last($this->steps);
            }
        } else {
            $this->steps[$parent]['children'][] = $call;
        }
    }

    /**
     * @return bool false when a call is still running: what the model thinks then is not a step of its own
     */
    public function openReasoning(): bool
    {
        if (null !== $this->openStep()) {
            return false;
        }

        $this->open(self::REASONING, null);

        return true;
    }

    public function closeReasoning(): bool
    {
        $step = $this->openStep();
        if (null === $step || self::REASONING !== $this->steps[$step]['tool']) {
            return false;
        }

        $this->close(true);

        return true;
    }

    /**
     * @param list<Step> $steps
     *
     * @return list<Step> the tool calls, without the thinking between them
     */
    public static function toolCalls(array $steps): array
    {
        return array_values(array_filter($steps, static fn (array $step): bool => self::REASONING !== $step['tool']));
    }

    /**
     * Notes which calendar or feed the running call read: stored with the step, never serialized to the
     * model nor to the client, so "used by" can follow a source through renames.
     */
    public function attachSource(string $type, int $id): void
    {
        $source = ['type' => $type, 'id' => $id];
        $this->change(static function (array $call) use ($source): array {
            if (!\in_array($source, $call['sources'] ?? [], true)) {
                $call['sources'][] = $source;
            }

            return $call;
        });
    }

    /**
     * Notes the site of a link the running call handed to the model (a search result, a feed entry), for the
     * client: the first MAX_HOSTS distinct ones, which is what a step has room to show.
     */
    public function attachLink(string $url): void
    {
        $host = parse_url($url, \PHP_URL_HOST);
        if (!\is_string($host) || '' === $host) {
            return;
        }

        $host = preg_replace('/^www\./', '', $host) ?? $host;
        $this->change(static function (array $call) use ($host): array {
            $hosts = $call['hosts'] ?? [];
            if (!\in_array($host, $hosts, true) && \count($hosts) < self::MAX_HOSTS) {
                $call['hosts'] = [...$hosts, $host];
            }

            return $call;
        });
    }

    /**
     * An image, sound, video or file the running call made, by uuid and kind: unlike a source it is meant for
     * the client, which shows it under the answer.
     */
    public function attachMedia(string $uuid, MediaKind $kind, ?string $filename = null, ?int $size = null): void
    {
        $media = ['id' => $uuid, 'kind' => $kind->value];
        if (null !== $filename) {
            $media['filename'] = $filename;
        }
        if (null !== $size) {
            $media['size'] = $size;
        }

        $this->change(static function (array $call) use ($media): array {
            $call['media'][] = $media;

            return $call;
        });
    }

    /**
     * The artifact the running call wrote, at the version it left it: the client opens it from the step.
     */
    public function attachArtifact(string $uuid, int $version, ArtifactType $type, string $title): void
    {
        $artifact = ['id' => $uuid, 'version' => $version, 'type' => $type->value, 'title' => $title];
        $this->change(static fn (array $call): array => array_replace($call, ['artifact' => $artifact]));
    }

    /**
     * Calls run one after the other, so the open step is always the last one, and a sub-task's call the
     * last child of it: $nested closes that call and never the delegation around it.
     */
    public function close(bool $ok, bool $nested = false): void
    {
        $now = $this->clock->now()->format(\DATE_ATOM);
        $this->change(static fn (array $call): array => array_replace($call, ['ended_at' => $now, 'ok' => $ok]), $nested);
    }

    /**
     * @return list<Step>
     */
    public function steps(): array
    {
        return $this->steps;
    }

    private function openStep(): ?int
    {
        // delegations running side by side: each one's calls go under its own step, not under the last one opened
        $slot = $this->slot?->current();
        if (null !== $slot && isset($this->delegations[$slot])) {
            return null === $this->steps[$this->delegations[$slot]]['ended_at'] ? $this->delegations[$slot] : null;
        }

        $last = array_key_last($this->steps);

        return null === $last || null !== $this->steps[$last]['ended_at'] ? null : $last;
    }

    /**
     * Applies a change to a call still running: by default the innermost one (the call a sub-task has open
     * inside the open step, else that step), a sub-task's call only, or the step only.
     *
     * @param \Closure(Call): Call $change
     */
    private function change(\Closure $change, ?bool $nested = null): void
    {
        $step = $this->openStep();
        if (null === $step) {
            return;
        }

        $children = $this->steps[$step]['children'] ?? [];
        $child = array_key_last($children);
        $childIsOpen = null !== $child && null === $children[$child]['ended_at'];

        if (false !== $nested && $childIsOpen) {
            $this->steps[$step]['children'][$child] = $change($children[$child]);
        } elseif (true !== $nested) {
            $this->steps[$step] = $change($this->steps[$step]);
        }
    }

    public function reset(): void
    {
        $this->delegations = [];
        $this->steps = [];
        $this->userId = $this->conversationId = $this->streamId = null;
    }
}
