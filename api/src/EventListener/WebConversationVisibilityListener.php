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

use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\MessageAttachment;
use App\Http\RequestPath;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A terminal conversation its owner did not share does not exist for the browser: whatever route of
 * the web API is handed one, or a message or a file of one, answers as for an unknown address.
 * Checked here once, on what the controller is about to receive, so that a route added later
 * cannot forget it. The terminal's own API (`/api/cli`) is not concerned.
 */
final readonly class WebConversationVisibilityListener
{
    public const string PATH_PREFIX = '/api/web';

    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: 30)]
    public function onControllerArguments(ControllerArgumentsEvent $event): void
    {
        if (!RequestPath::isUnder($event->getRequest(), self::PATH_PREFIX)) {
            return;
        }

        foreach ($event->getArguments() as $argument) {
            if (true === self::conversationOf($argument)?->isHiddenFromWeb()) {
                throw new NotFoundHttpException();
            }
        }
    }

    private static function conversationOf(mixed $argument): ?Conversation
    {
        return match (true) {
            $argument instanceof Conversation => $argument,
            $argument instanceof ChatMessage => $argument->getConversation(),
            $argument instanceof MessageAttachment => $argument->getMessage()?->getConversation(),
            default => null,
        };
    }
}
