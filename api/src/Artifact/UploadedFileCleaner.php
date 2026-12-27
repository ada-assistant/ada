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

namespace App\Artifact;

use App\Entity\Artifact;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Events;

#[AsEntityListener(event: Events::postRemove, entity: Artifact::class)]
final readonly class UploadedFileCleaner
{
    public function __construct(private UploadedFileStorage $storage)
    {
    }

    public function __invoke(Artifact $artifact, PostRemoveEventArgs $args): void
    {
        $this->storage->delete($artifact);
    }
}
