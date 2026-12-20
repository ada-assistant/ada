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

namespace App\Api\Presenter;

use App\Api\Resource\ArtifactRefResource;
use App\Api\Resource\MediaResource;
use App\Api\Resource\MessageQuoteResource;
use App\Api\Resource\MessageResource;
use App\Api\Resource\SourceResource;
use App\Api\Resource\StepArgumentResource;
use App\Api\Resource\StepResource;
use App\Entity\ChatMessage;
use App\Entity\MessageAttachment;
use App\Repository\MessageAttachmentRepository;
use App\Schedule\TaskRunQuote;
use App\Tool\Support\ToolMetadataRegistry;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class MessagePresenter
{
    public function __construct(
        private ToolMetadataRegistry $toolMetadataRegistry,
        private TranslatorInterface $translator,
        private MessageAttachmentRepository $attachmentRepository,
    ) {
    }

    /**
     * A page of messages with one query for all their attachments instead of one each.
     *
     * @param list<ChatMessage> $messages
     *
     * @return list<MessageResource>
     */
    public function presentAll(array $messages): array
    {
        $attachments = $this->attachmentRepository->findByMessages($messages);

        return array_map(fn (ChatMessage $message): MessageResource => $this->present($message, $attachments[$message->getId() ?? 0] ?? []), $messages);
    }

    /**
     * @param list<MessageAttachment>|null $attachments when the caller already loaded them
     */
    public function present(ChatMessage $message, ?array $attachments = null): MessageResource
    {
        ['question' => $question, 'quote' => $quote] = TaskRunQuote::split((string) $message->getContent());

        return new MessageResource(
            $message->getId(),
            $message->getRole(),
            null === $quote ? $message->getContent() : $question,
            $message->isError(),
            null !== $message->getReasoning() && '' !== $message->getReasoning(),
            $message->getCreatedAt()?->format(\DATE_ATOM),
            // rows saved before citations existed carry neither index nor host
            array_map(
                static fn (array $s, int $position): SourceResource => new SourceResource(
                    $s['name'],
                    $s['reference'],
                    $s['snippet'],
                    $s['index'] ?? $position + 1,
                    $s['host'] ?? self::hostOf($s['reference']),
                ),
                $message->getSources() ?? [],
                array_keys($message->getSources() ?? []),
            ),
            $message->getModel(),
            $message->getReasoningMode(),
            $this->steps($message->getSteps() ?? []),
            $message->getDurationMs(),
            array_map(MediaResource::ofAttachment(...), $attachments ?? $message->getAttachments()->toArray()),
            $message->getAuthorName(),
            null === $quote ? null : new MessageQuoteResource($quote['task'], $quote['date'], $quote['text']),
        );
    }

    /**
     * @param list<array{tool: string, detail: string|null, started_at: string, ended_at: string|null, ok: bool|null, media?: list<array{id: string, kind: string, filename?: string, size?: int}>, hosts?: list<string>, artifact?: array{id: string, version: int, type: string, title: string}, arguments?: list<array{name: string, value: string|null}>, children?: list<array{tool: string, detail: string|null, started_at: string, ended_at: string|null, ok: bool|null, arguments?: list<array{name: string, value: string|null}>}>}> $steps
     *
     * @return list<StepResource>
     */
    public function steps(array $steps): array
    {
        return array_map($this->step(...), $steps);
    }

    private static function hostOf(string $reference): string
    {
        $host = parse_url($reference, \PHP_URL_HOST);

        return \is_string($host) ? (preg_replace('/^www\./', '', $host) ?? $host) : '';
    }

    /**
     * @param array{tool: string, detail: string|null, started_at: string, ended_at: string|null, ok: bool|null, media?: list<array{id: string, kind: string, filename?: string, size?: int}>, hosts?: list<string>, artifact?: array{id: string, version: int, type: string, title: string}, arguments?: list<array{name: string, value: string|null}>, children?: list<array{tool: string, detail: string|null, started_at: string, ended_at: string|null, ok: bool|null, arguments?: list<array{name: string, value: string|null}>}>} $step
     */
    private function step(array $step): StepResource
    {
        $metadata = $this->toolMetadataRegistry->forTool($step['tool']);

        return new StepResource(
            $step['tool'],
            // the request locale is the owner's (UserLocaleListener)
            $this->translator->trans($metadata->label),
            $metadata->icon,
            $step['detail'],
            $step['started_at'],
            $step['ended_at'],
            $step['ok'],
            array_map(static fn (array $media): MediaResource => MediaResource::of($media['id'], $media['kind'], $media['filename'] ?? null, $media['size'] ?? null), $step['media'] ?? []),
            array_map($this->step(...), $step['children'] ?? []),
            $step['hosts'] ?? [],
            array_map(static fn (array $argument): StepArgumentResource => new StepArgumentResource($argument['name'], $argument['value']), $step['arguments'] ?? []),
            isset($step['artifact']) ? ArtifactRefResource::of($step['artifact']) : null,
        );
    }
}
