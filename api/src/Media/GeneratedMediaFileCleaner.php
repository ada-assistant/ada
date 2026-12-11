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

use App\Entity\GeneratedMedia;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Events;

/**
 * The foreign keys cascade in SQL, which no ORM event sees: Conversation (and so User) removes its
 * media through the ORM instead, and this drops the file of each one.
 */
#[AsEntityListener(event: Events::postRemove, entity: GeneratedMedia::class)]
final readonly class GeneratedMediaFileCleaner
{
    public function __construct(private GeneratedMediaStorage $storage)
    {
    }

    public function __invoke(GeneratedMedia $media, PostRemoveEventArgs $args): void
    {
        $this->storage->delete($media);
    }
}
