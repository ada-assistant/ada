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

namespace App\Attachment;

use App\Entity\MessageAttachment;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Events;

/**
 * The foreign keys cascade in SQL, which no ORM event sees: ChatMessage (and so Conversation and User)
 * removes its attachments through the ORM instead, and this drops the file of each one.
 */
#[AsEntityListener(event: Events::postRemove, entity: MessageAttachment::class)]
final readonly class AttachmentFileCleaner
{
    public function __construct(private AttachmentStorage $storage)
    {
    }

    public function __invoke(MessageAttachment $attachment, PostRemoveEventArgs $args): void
    {
        $this->storage->delete($attachment);
    }
}
