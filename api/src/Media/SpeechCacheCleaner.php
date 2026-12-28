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
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Events;

/**
 * A conversation that is deleted, by hand, with its account or because it was temporary, takes the answers
 * read aloud with it: nothing waits for the hourly purge.
 */
#[AsEntityListener(event: Events::postRemove, entity: Conversation::class)]
final readonly class SpeechCacheCleaner
{
    public function __construct(private SpeechCache $cache)
    {
    }

    public function __invoke(Conversation $conversation, PostRemoveEventArgs $args): void
    {
        $this->cache->forget($conversation);
    }
}
