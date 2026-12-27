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

namespace App\Tests\EventListener;

use App\Ai\ConversationContext;
use App\Entity\Conversation;
use App\Entity\User;
use App\EventListener\ToolCallFailureListener;
use App\Mcp\Exception\McpException;
use App\Mcp\Http\McpHttpException;
use App\Mcp\RemoteToolSourceInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\AI\Agent\Toolbox\Event\ToolCallFailed;
use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;

final class ToolCallFailureListenerTest extends TestCase
{
    private function makeEvent(string $toolName, \Throwable $exception): ToolCallFailed
    {
        $metadata = new Tool(
            new ExecutionReference(\stdClass::class),
            $toolName,
            'A test tool',
        );

        return new ToolCallFailed(new \stdClass(), $metadata, ['title' => 'Test task'], $exception);
    }

    public function testLogsErrorWithToolNameAndException(): void
    {
        $exception = new \RuntimeException('No authenticated user context.');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('log')
            ->with(
                LogLevel::ERROR,
                $this->stringContains('schedule_create'),
                $this->callback(static function (array $context) use ($exception): bool {
                    return 'schedule_create' === $context['tool']
                        && $exception === $context['exception'];
                }),
            );

        $listener = new ToolCallFailureListener(new ConversationContext(), $logger);
        $listener($this->makeEvent('schedule_create', $exception));
    }

    public function testLogsConversationContextWhenAvailable(): void
    {
        $user = new User();
        $conversation = new Conversation();
        $conversation->setOwner($user);

        $context = new ConversationContext();
        $context->set($conversation);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('log')
            ->with(
                $this->anything(),
                $this->isString(),
                $this->callback(static function (array $ctx): bool {
                    // conversation_id may be null (no DB auto-increment in unit tests) but the key must exist
                    return \array_key_exists('conversation_id', $ctx)
                        && \array_key_exists('owner_id', $ctx);
                }),
            );

        $listener = new ToolCallFailureListener($context, $logger);
        $listener($this->makeEvent('schedule_create', new \RuntimeException('Boom')));
    }

    public function testLogsErrorEvenWithoutConversationContext(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('log');

        $listener = new ToolCallFailureListener(new ConversationContext(), $logger);
        $listener($this->makeEvent('some_tool', new \RuntimeException('No context')));
    }

    public function testABadArgumentFromTheModelIsOnlyAWarning(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('log')->with(LogLevel::WARNING);

        $listener = new ToolCallFailureListener(new ConversationContext(), $logger);
        $listener($this->makeEvent('rss_list_entries', new \InvalidArgumentException('No subscribed feed named "x".')));
    }

    #[DataProvider('failuresThatAreNotOurs')]
    public function testAFailureThatIsNotOursIsOnlyAWarning(\Throwable $exception): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('log')->with(LogLevel::WARNING);

        (new ToolCallFailureListener(new ConversationContext(), $logger))($this->makeEvent('web_fetch', $exception));
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function failuresThatAreNotOurs(): iterable
    {
        yield 'arguments the schema refuses' => [new InvalidToolCallArgumentsException('Invalid arguments provided for "web_search" tool.')];
        yield 'a site that does not answer' => [new TimeoutException('Idle timeout reached for "https://example.com/".')];
        yield 'a host that does not resolve' => [new TransportException('Could not resolve host: example.invalid')];
    }

    public function testOnlyTheArgumentNamesAreLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('log')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->callback(static fn (array $ctx): bool => ['title'] === $ctx['argument_keys'] && !\array_key_exists('arguments', $ctx)),
            );

        (new ToolCallFailureListener(new ConversationContext(), $logger))($this->makeEvent('schedule_create', new \RuntimeException('Boom')));
    }

    public function testAConnectorAskingToSignInIsOnlyInformational(): void
    {
        $source = $this->createStub(RemoteToolSourceInterface::class);
        $exception = McpException::requestFailed($source, new McpHttpException('The server requires authentication.', true));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('log')->with(LogLevel::INFO);

        (new ToolCallFailureListener(new ConversationContext(), $logger))($this->makeEvent('mcp_notion_search', $exception));
    }
}
