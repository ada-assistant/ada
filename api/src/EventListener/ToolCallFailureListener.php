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

use App\Ai\ConversationContext;
use App\Mcp\Exception\McpException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\AI\Agent\Toolbox\Event\ToolCallFailed;
use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

// logs at error level: the vendor Toolbox only warns, which fingers_crossed discards in prod.
// what is not ours to fix is the exception, and ExplainingToolbox hands the reason back to the model:
// a bad argument (refused by the tool, or by the vendor against its schema) and a site that does not answer.
#[AsEventListener]
final readonly class ToolCallFailureListener
{
    public function __construct(
        private ConversationContext $conversationContext,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ToolCallFailed $event): void
    {
        $conversation = $this->conversationContext->get();

        $exception = $event->getException();
        $level = match (true) {
            // a connector asking the user to sign in is an expected state, not a fault
            $exception instanceof McpException && $exception->isAuthRequired() => LogLevel::INFO,
            $exception instanceof \InvalidArgumentException,
            $exception instanceof InvalidToolCallArgumentsException,
            $exception instanceof TransportExceptionInterface => LogLevel::WARNING,
            default => LogLevel::ERROR,
        };

        $this->logger->log($level, \sprintf('AI tool "%s" execution failed.', $event->getDefinition()->getName()), [
            'tool' => $event->getDefinition()->getName(),
            // names only: the values are the user's content, and an error reaches Sentry
            'argument_keys' => array_keys($event->getArguments()),
            'conversation_id' => $conversation?->getId(),
            'owner_id' => $conversation?->getOwner()?->getId(),
            'exception' => $exception,
        ]);
    }
}
