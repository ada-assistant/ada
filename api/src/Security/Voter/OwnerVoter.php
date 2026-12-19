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

namespace App\Security\Voter;

use App\Entity\Artifact;
use App\Entity\Calendar;
use App\Entity\Conversation;
use App\Entity\Feed;
use App\Entity\GeneratedMedia;
use App\Entity\McpConnector;
use App\Entity\Memory;
use App\Entity\MemoryFact;
use App\Entity\MemoryFactArchive;
use App\Entity\MemoryTheme;
use App\Entity\MessageAttachment;
use App\Entity\Notification;
use App\Entity\Project;
use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Entity\WebSession;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<'OWNER', Artifact|Memory|MemoryFact|MemoryFactArchive|MemoryTheme|ScheduledTask|Calendar|Feed|Project|UserDevice|WebSession|Conversation|GeneratedMedia|MessageAttachment|Notification>
 */
final class OwnerVoter extends Voter
{
    protected function supports(string $attribute, mixed $subject): bool
    {
        return 'OWNER' === $attribute
            && ($subject instanceof Memory
                || $subject instanceof Artifact
                || $subject instanceof MemoryFact
                || $subject instanceof MemoryFactArchive
                || $subject instanceof MemoryTheme
                || $subject instanceof ScheduledTask
                || $subject instanceof Calendar
                || $subject instanceof Feed
                || $subject instanceof McpConnector
                || $subject instanceof Project
                || $subject instanceof UserDevice
                || $subject instanceof WebSession
                || $subject instanceof Conversation
                || $subject instanceof GeneratedMedia
                || $subject instanceof MessageAttachment
                || $subject instanceof Notification);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        return $subject->getOwner() === $user;
    }
}
