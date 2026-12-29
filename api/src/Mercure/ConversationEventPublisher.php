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

namespace App\Mercure;

use App\Api\Presenter\ApprovalPresenter;
use App\Api\Resource\MediaResource;
use App\Channel\ChannelProgressRelay;
use App\Entity\Conversation;
use App\Entity\MessageAttachment;
use App\Entity\ToolApprovalRequest;
use App\Repository\ConversationRepository;
use App\Tool\Support\ToolMetadataRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The realtime protocol of a conversation, shared by the CLI TUI and the web SPA, on the topic
 * `user/{userId}/conversation/{conversationId}/events`. A terminal conversation is published on
 * `user/{userId}/terminal/{conversationId}/events` instead, which the browser's subscription does
 * not cover, and on the first one too only while its owner shares it with the web app. Every
 * payload carries `conversation_id`, since the SSE `data` does not say which topic it came from.
 *
 * One `type` per method.
 *
 * Memoizes the linked device / owner locale per conversation id for the lifetime of the
 * request — ResetInterface clears it between Messenger messages in worker-chat, the same pattern
 * as App\Ai\ConversationContext.
 */
class ConversationEventPublisher implements ResetInterface
{
    /** @var array<int, Conversation|null> */
    private array $conversations = [];

    public function __construct(
        private readonly HubInterface $hub,
        private readonly ConversationRepository $conversationRepository,
        private readonly ToolMetadataRegistry $toolMetadataRegistry,
        private readonly TranslatorInterface $translator,
        private readonly ApprovalPresenter $approvalPresenter,
        private readonly NormalizerInterface $normalizer,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?ChannelProgressRelay $channelProgress = null,
    ) {
    }

    public function reset(): void
    {
        $this->conversations = [];
    }

    /**
     * @param list<MessageAttachment> $attachments
     */
    public function publishUserMessage(int $userId, int $conversationId, string $content, ?int $messageId = null, ?\DateTimeImmutable $createdAt = null, array $attachments = [], ?string $authorName = null): void
    {
        $this->publish($userId, $conversationId, [
            'type' => 'user_message',
            'message_id' => $messageId,
            'content' => $content,
            'created_at' => $createdAt?->format(\DATE_ATOM),
            'attachments' => array_map(fn (MessageAttachment $a): mixed => $this->normalizer->normalize(MediaResource::ofAttachment($a)), $attachments),
            'author_name' => $authorName,
        ]);
    }

    public function publishTyping(int $userId, int $conversationId): void
    {
        $this->publish($userId, $conversationId, ['type' => 'typing']);
    }

    public function clearTyping(int $userId, int $conversationId): void
    {
        $this->publish($userId, $conversationId, ['type' => 'typing_cleared']);
    }

    /**
     * @param list<array{tool: string, detail: string|null, started_at: string, ended_at: string|null, ok: bool|null, media?: list<array{id: string, kind: string, filename?: string, size?: int}>}>|null $steps
     */
    public function startAssistantStream(int $userId, int $conversationId, string $streamId, string $content = '', ?string $toolName = null, bool $hasReasoning = false, ?string $model = null, ?string $reasoningMode = null, ?array $steps = null): void
    {
        $this->publish($userId, $conversationId, [
            'type' => 'assistant_start',
            'stream_id' => $streamId,
            'content' => $content,
            'tool' => $this->toolPayload($toolName, $conversationId),
            'has_reasoning' => $hasReasoning,
            'model' => $model,
            'reasoning_mode' => $reasoningMode,
            'steps' => $this->stepsPayload($steps, $conversationId),
        ]);
        $this->relayToThread($conversationId, $content, $toolName);
    }

    /**
     * @param list<array{name: string, reference: string, snippet: string, index: int, host: string}>                                                                                                     $sources
     * @param list<array{tool: string, detail: string|null, started_at: string, ended_at: string|null, ok: bool|null, media?: list<array{id: string, kind: string, filename?: string, size?: int}>}>|null $steps
     * @param string|null                                                                                                                                                                                 $reasoningFallback 'length' when the output budget was spent
     *                                                                                                                                                                                                                       thinking, null otherwise
     * @param array{prompt_tokens: int, completion_tokens: int, cached_tokens: int, context_tokens: int}|null                                                                                             $usage             carried by the final frame only: the turn's totals, and the last request's size
     */
    public function updateAssistantStream(int $userId, int $conversationId, string $streamId, string $accumulatedText, bool $isFinal = false, ?string $toolName = null, array $sources = [], bool $hasReasoning = false, ?string $reasoningFallback = null, ?array $steps = null, ?array $usage = null): void
    {
        $this->publish($userId, $conversationId, [
            'type' => $isFinal ? 'assistant_final' : 'assistant_update',
            'stream_id' => $streamId,
            'content' => $accumulatedText,
            'tool' => $this->toolPayload($toolName, $conversationId),
            'sources' => $sources,
            'has_reasoning' => $hasReasoning,
            'reasoning_fallback' => $reasoningFallback,
            'steps' => $this->stepsPayload($steps, $conversationId),
        ] + (null !== $usage ? ['usage' => $usage] : []));
        // the final text reaches the thread with the end of the turn, sources and all
        if (!$isFinal) {
            $this->relayToThread($conversationId, $accumulatedText, $toolName);
        }
    }

    /**
     * Cumulative list of the turn's tool calls, pushed while a long call runs.
     *
     * @param list<array{tool: string, detail: string|null, started_at: string, ended_at: string|null, ok: bool|null, media?: list<array{id: string, kind: string, filename?: string, size?: int}>}> $steps
     */
    public function publishSteps(int $userId, int $conversationId, string $streamId, array $steps): void
    {
        $this->publish($userId, $conversationId, [
            'type' => 'assistant_steps',
            'stream_id' => $streamId,
            'steps' => $this->stepsPayload($steps, $conversationId),
        ]);
    }

    /**
     * A turn that waited for an approval goes on: the bubble of the answer it left becomes this stream's.
     *
     * @param list<array{tool: string, detail: string|null, started_at: string, ended_at: string|null, ok: bool|null, media?: list<array{id: string, kind: string, filename?: string, size?: int}>}> $steps what that answer showed, the call that waited left out
     */
    public function resumeAssistantStream(int $userId, int $conversationId, string $streamId, int $messageId, array $steps): void
    {
        $this->publish($userId, $conversationId, [
            'type' => 'assistant_resumed',
            'stream_id' => $streamId,
            'message_id' => $messageId,
            'steps' => $this->stepsPayload($steps, $conversationId),
        ]);
    }

    public function removeAssistantStream(int $userId, int $conversationId, string $streamId): void
    {
        $this->publish($userId, $conversationId, ['type' => 'assistant_removed', 'stream_id' => $streamId]);
    }

    public function publishError(int $userId, int $conversationId, string $message, ?string $streamId = null, bool $showActions = true, ?string $tierName = null): void
    {
        $this->publish($userId, $conversationId, [
            'type' => 'error',
            'message' => $message,
            'stream_id' => $streamId,
            'show_actions' => $showActions,
            'tier_name' => $tierName,
        ]);
    }

    public function publishToolApprovalRequest(int $userId, int $conversationId, ToolApprovalRequest $request): void
    {
        $resource = $this->approvalPresenter->present($request, $this->localeFor($conversationId));

        $payload = $this->normalizer->normalize($resource);
        \assert(\is_array($payload));

        $this->publish($userId, $conversationId, ['type' => 'approval_request'] + $payload);
    }

    public function removeToolApprovalRequest(int $userId, int $conversationId, int $requestId): void
    {
        $this->publish($userId, $conversationId, ['type' => 'approval_removed', 'id' => $requestId]);
    }

    public function publishConnectorAuthRequired(int $userId, int $conversationId, int $connectorId, string $label): void
    {
        $this->publish($userId, $conversationId, ['type' => 'connector_auth_required', 'connector_id' => $connectorId, 'label' => $label]);
    }

    public function publishCompacted(int $userId, int $conversationId, int $folded): void
    {
        $this->publish($userId, $conversationId, ['type' => 'conversation_compacted', 'folded' => $folded]);
    }

    public function publishTurnComplete(int $userId, int $conversationId): void
    {
        $this->publish($userId, $conversationId, ['type' => 'turn_complete']);
    }

    /**
     * Absent (null) when the caller has nothing to say about the steps: a client keeps the ones it
     * knows, so only a list the publisher was given overrides them.
     *
     * @param list<array{tool: string, detail: string|null, started_at: string, ended_at: string|null, ok: bool|null, media?: list<array{id: string, kind: string, filename?: string, size?: int}>}>|null $steps
     *
     * @return list<array<string, mixed>>|null
     */
    private function stepsPayload(?array $steps, int $conversationId): ?array
    {
        if (null === $steps) {
            return null;
        }

        $locale = $this->localeFor($conversationId);

        return array_map(fn (array $step): array => $this->stepPayload($step, $locale), $steps);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    private function stepPayload(array $step, ?string $locale): array
    {
        $metadata = $this->toolMetadataRegistry->forTool($step['tool']);

        return [
            'tool' => $step['tool'],
            'label' => $this->translator->trans($metadata->label, locale: $locale),
            'icon' => $metadata->icon,
            'detail' => $step['detail'],
            'started_at' => $step['started_at'],
            'ended_at' => $step['ended_at'],
            'ok' => $step['ok'],
            'media' => array_map(fn (array $media): mixed => $this->normalizer->normalize(MediaResource::of($media['id'], $media['kind'], $media['filename'] ?? null, $media['size'] ?? null)), $step['media'] ?? []),
            'children' => array_map(fn (array $child): array => $this->stepPayload($child, $locale), $step['children'] ?? []),
            'hosts' => $step['hosts'] ?? [],
            'arguments' => $step['arguments'] ?? [],
            'artifact' => $step['artifact'] ?? null,
        ];
    }

    /**
     * @return array{name: string, label: string, icon: string}|null
     */
    private function toolPayload(?string $toolName, int $conversationId): ?array
    {
        if (null === $toolName) {
            return null;
        }

        $metadata = $this->toolMetadataRegistry->forTool($toolName);

        return [
            'name' => $toolName,
            'label' => $this->translator->trans($metadata->label, locale: $this->localeFor($conversationId)),
            'icon' => $metadata->icon,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function publish(int $userId, int $conversationId, array $payload): void
    {
        try {
            $this->hub->publish(new Update(
                $this->topics($userId, $conversationId),
                json_encode(['conversation_id' => $conversationId] + $payload, \JSON_THROW_ON_ERROR),
                true,
            ));
        } catch (\Throwable $e) {
            // the turn itself keeps going or fails on its own terms: this says the cause was the hub, not the model
            $this->logger?->error('The Mercure hub refused a conversation event.', ['conversation_id' => $conversationId, 'owner_id' => $userId, 'event_type' => $payload['type'] ?? null, 'exception' => $e]);

            throw $e;
        }
    }

    public static function terminalTopic(int $userId, int $conversationId): string
    {
        return 'user/'.$userId.'/terminal/'.$conversationId.'/events';
    }

    /**
     * @return list<string>
     */
    private function topics(int $userId, int $conversationId): array
    {
        $web = 'user/'.$userId.'/conversation/'.$conversationId.'/events';
        $conversation = $this->conversation($conversationId);
        if (true !== $conversation?->isCli()) {
            return [$web];
        }

        $terminal = self::terminalTopic($userId, $conversationId);

        return $conversation->isHiddenFromWeb() ? [$terminal] : [$terminal, $web];
    }

    // a conversation held in a messaging app follows its answer there too
    private function relayToThread(int $conversationId, string $text, ?string $toolName): void
    {
        if (null === $this->channelProgress) {
            return;
        }
        $conversation = $this->conversation($conversationId);
        if (null === $conversation?->getChannel()) {
            return;
        }

        try {
            $this->channelProgress->progress($conversation, $text, $this->toolPayload($toolName, $conversationId)['label'] ?? null);
        } catch (\Throwable $e) {
            $this->logger?->warning('The progress of an answer could not be queued for its messaging app.', ['conversation_id' => $conversationId, 'exception' => $e]);
        }
    }

    private function conversation(int $conversationId): ?Conversation
    {
        if (\array_key_exists($conversationId, $this->conversations)) {
            return $this->conversations[$conversationId];
        }

        return $this->conversations[$conversationId] = $this->conversationRepository->find($conversationId);
    }

    private function localeFor(int $conversationId): ?string
    {
        return $this->conversation($conversationId)?->getOwner()?->getLocale();
    }
}
