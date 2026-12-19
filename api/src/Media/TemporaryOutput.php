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
use Doctrine\ORM\EntityManagerInterface;

/**
 * What a temporary conversation made leaves with it: nothing of it reaches the library. Every other
 * conversation leaves its artifacts and files to their owner.
 */
final readonly class TemporaryOutput
{
    public function __construct(
        private ArtifactRepository $artifacts,
        private GeneratedMediaRepository $media,
        private EntityManagerInterface $entityManager,
    ) {
    }

    // to call before the conversation is removed, in the same flush
    public function discard(Conversation $conversation): void
    {
        if (!$conversation->isTemporary()) {
            return;
        }

        $this->artifacts->purgeTemporaryOf($conversation);
        // one entity at a time: only a postRemove reaches the cleaner of the file on disk
        foreach ($this->media->findBy(['conversation' => $conversation]) as $media) {
            $this->entityManager->remove($media);
        }
    }
}
