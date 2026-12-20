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

use App\Entity\Conversation;
use App\Repository\ArtifactRepository;
use App\Repository\GeneratedMediaRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;

/**
 * What a temporary conversation made leaves with it: nothing of it reaches the library. Every other
 * conversation leaves its artifacts and files to their owner.
 *
 * A listener rather than a call each place a conversation is removed: one forgotten would leave artifacts and
 * files nobody can list or delete, counted in their owner's storage for good.
 */
#[AsEntityListener(event: Events::preRemove, entity: Conversation::class)]
final readonly class TemporaryOutput
{
    public function __construct(
        private ArtifactRepository $artifacts,
        private GeneratedMediaRepository $media,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(Conversation $conversation, PreRemoveEventArgs $args): void
    {
        if (!$conversation->isTemporary()) {
            return;
        }

        // at once and without their entities: an artifact has no file, and its versions are megabytes of text
        $this->artifacts->purgeTemporaryOf($conversation);
        // one entity at a time, in the flush that removes the conversation: only a postRemove reaches the cleaner of the file
        foreach ($this->media->findBy(['conversation' => $conversation]) as $media) {
            $this->entityManager->remove($media);
        }
    }
}
