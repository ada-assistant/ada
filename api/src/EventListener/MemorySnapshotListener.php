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

namespace App\EventListener;

use App\Entity\User;
use App\Repository\ConversationRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * An open conversation keeps the memory it first read (Conversation::$memorySnapshot), so that the
 * nightly rewriting of a summary does not move its prompt prefix. What the owner does to their memory
 * is another matter: a fact deleted, corrected or made private must stop being sent at once, so every
 * write of the memory API drops their snapshots. Keyed on the route name, so a new route cannot forget.
 */
#[AsEventListener]
final readonly class MemorySnapshotListener
{
    private const string ROUTES = 'api_web_memory_';

    public function __construct(
        private Security $security,
        private ConversationRepository $conversations,
    ) {
    }

    public function __invoke(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->isMethodSafe() || !$event->getResponse()->isSuccessful()) {
            return;
        }

        if (!str_starts_with((string) $request->attributes->get('_route'), self::ROUTES)) {
            return;
        }

        $user = $this->security->getUser();
        if ($user instanceof User) {
            $this->conversations->forgetMemorySnapshots($user);
        }
    }
}
