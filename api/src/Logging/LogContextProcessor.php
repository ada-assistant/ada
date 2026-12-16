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

namespace App\Logging;

use App\Ai\ConversationContext;
use App\Entity\User;
use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Stamps every record with the conversation and the owner it happened for, so a line from a
 * worker or a request can be tied to one chat turn in the log file and in a Sentry event, and with
 * the version of Ada that wrote it. A key the call site already put in its own context wins.
 */
#[AsMonologProcessor]
final readonly class LogContextProcessor
{
    public function __construct(
        private ConversationContext $conversationContext,
        private TokenStorageInterface $tokenStorage,
        #[Autowire('%ada.version%')]
        private ?string $version = null,
    ) {
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $conversation = $this->conversationContext->get();
        $owner = $conversation?->getOwner();
        if (!$owner instanceof User) {
            $user = $this->tokenStorage->getToken()?->getUser();
            $owner = $user instanceof User ? $user : null;
        }

        $extra = $record->extra;
        if (null !== $this->version && '' !== $this->version) {
            $extra['ada_version'] = $this->version;
        }
        if (null !== $conversation && !\array_key_exists('conversation_id', $record->context)) {
            $extra['conversation_id'] = $conversation->getId();
        }
        if (null !== $owner && !\array_key_exists('owner_id', $record->context)) {
            $extra['owner_id'] = $owner->getId();
        }

        return $extra === $record->extra ? $record : $record->with(extra: $extra);
    }
}
