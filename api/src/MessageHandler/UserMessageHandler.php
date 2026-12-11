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

namespace App\MessageHandler;

use App\Ai\ConversationRunner;
use App\Entity\User;
use App\Message\UserMessage;
use App\Repository\UserRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class UserMessageHandler
{
    public function __construct(
        private ConversationRunner $runner,
        private UserRepository $userRepository,
    ) {
    }

    public function __invoke(UserMessage $message): void
    {
        $owner = null;
        if (null !== $message->ownerId) {
            $found = $this->userRepository->find($message->ownerId);
            if ($found instanceof User) {
                $owner = $found;
            }
        }

        $this->runner->run($message, $owner);
    }
}
