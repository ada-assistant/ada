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

namespace App\Media;

use App\Ai\ConversationContext;
use App\Ai\Streaming\TurnStepCollector;
use App\Artifact\StorageQuota;
use App\Entity\GeneratedMedia;
use App\Entity\User;
use App\Enum\MediaKind;
use App\Quota\TokenQuotaManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Keeps what a generator returned — file, row, and the step that shows it — for the generation
 * tools and the file tools.
 */
final readonly class GeneratedMediaRecorder
{
    public function __construct(
        private ConversationContext $conversationContext,
        private GeneratedMediaStorage $files,
        private EntityManagerInterface $entityManager,
        private TurnStepCollector $steps,
        private TokenQuotaManager $quota,
        private LoggerInterface $logger,
        private StorageQuota $storage,
    ) {
    }

    // asked before the paid call, not after it
    public function requireConversation(): void
    {
        $this->conversationContext->requireConversation();

        if (!$this->storage->hasRoomFor($this->conversationContext->requireOwner(), 0)) {
            throw new \RuntimeException(\sprintf('The storage space is full (%d MB), so nothing can be created. Do not retry; tell the user to delete files or artifacts from their library.', $this->storage->megabytes()));
        }
    }

    // for a call that bills the quota: it is otherwise only checked when a turn starts, and a video outlasts that check
    public function requireQuota(): void
    {
        $this->requireConversation();

        if ($this->quota->isExhausted($this->conversationContext->requireOwner())) {
            throw new \RuntimeException(\sprintf('The monthly quota is used up until %s, so nothing can be generated. Do not retry; tell the user.', $this->quota->getResetDate()->format('F j, Y')));
        }
    }

    /**
     * @param array{bytes: string, mime: string, cost?: array{input: int, output: int, raw_input: int, raw_output: int, model: string}} $result a generated file carries its cost, one a tool builds itself none
     */
    public function record(MediaKind $kind, array $result, string $prompt, string $model, ?string $filename = null): void
    {
        $media = new GeneratedMedia(
            $this->conversationContext->requireOwner(),
            $this->conversationContext->requireConversation(),
            $kind,
            $result['mime'],
            \strlen($result['bytes']),
            $prompt,
            $model,
            $filename,
        );
        $this->files->write($media, $result['bytes']);

        try {
            $this->entityManager->persist($media);
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            $this->files->delete($media);

            throw $e;
        }

        if (isset($result['cost'])) {
            $this->bill($this->conversationContext->requireOwner(), $kind, $model, $result['cost']);
        }

        $this->steps->attachMedia($media->getUuid()->toRfc4122(), $kind, $filename, null === $filename ? null : $media->getByteSize());
    }

    /**
     * @param array{input: int, output: int, raw_input: int, raw_output: int, model: string} $cost
     */
    private function bill(User $owner, MediaKind $kind, string $model, array $cost): void
    {
        if (0 === $cost['input'] + $cost['output']) {
            $this->logger->warning('A generated {kind} was not billed: its provider reported no usage and the model declares no quota_cost.', ['kind' => $kind->value, 'model' => $model]);
        }

        $this->quota->recordMedia($owner, $cost);
    }
}
