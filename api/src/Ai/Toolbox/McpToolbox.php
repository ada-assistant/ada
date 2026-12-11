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

namespace App\Ai\Toolbox;

use App\Mcp\ConnectorAuthNotifier;
use App\Mcp\Exception\McpException;
use App\Mcp\McpCatalog;
use App\Mcp\McpConnectionPool;
use App\Mcp\McpToolProxy;
use Mcp\Schema\Content\AudioContent;
use Mcp\Schema\Content\EmbeddedResource;
use Mcp\Schema\Content\ImageContent;
use Mcp\Schema\Content\ResourceLink;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Content\TextResourceContents;
use Mcp\Schema\Result\CallToolResult;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\Event\ToolCallArgumentsResolved;
use Symfony\AI\Agent\Toolbox\Event\ToolCallFailed;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\Event\ToolCallSucceeded;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionException;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\DependencyInjection\Attribute\AsTagDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Decorates every agent toolbox — *inside* App\Ai\Toolbox\ExplainingToolbox, so an MCP tool's
 * failure still gets explained to the model and the result cap still applies, and *outside* the
 * vendor Symfony\AI\Agent\Toolbox\Toolbox — with the MCP tools App\Mcp\McpCatalog exposes for the
 * current conversation's owner.
 *
 * getTools() only ever adds a schema — App\Mcp\McpToolProxy's ExecutionReference is never actually
 * reached, because execute() intercepts every ToolCall App\Mcp\McpCatalog::resolve() recognises
 * before it reaches the vendor Toolbox (whose own execution is reflection-based and could not run
 * a dynamic MCP schema anyway).
 *
 * The one thing this class exists to get right: it replays the exact event contract
 * Symfony\AI\Agent\Toolbox\Toolbox::execute() itself follows (ToolCallRequested →
 * ToolCallArgumentsResolved → ToolCallSucceeded/Failed). App\EventListener\ToolCallApprovalListener
 * listens for ToolCallRequested — skip it, and every MCP tool call (destructive ones included)
 * would run without ever asking the user for approval.
 */
#[AsTagDecorator('ai.toolbox', onInvalid: ContainerInterface::IGNORE_ON_INVALID_REFERENCE, within: ExplainingToolbox::class)]
final readonly class McpToolbox implements ToolboxInterface
{
    public function __construct(
        #[AutowireDecorated]
        private ToolboxInterface $inner,
        private McpCatalog $catalog,
        private McpConnectionPool $pool,
        private EventDispatcherInterface $eventDispatcher,
        private ConnectorAuthNotifier $authNotifier,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function getTools(): array
    {
        return [...$this->inner->getTools(), ...$this->catalog->tools()];
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        $resolved = $this->catalog->resolve($toolCall->getName());

        if (null === $resolved) {
            return $this->inner->execute($toolCall);
        }

        $definition = $this->catalog->definition($toolCall->getName());
        \assert(null !== $definition, 'resolve() and definition() read the same index.');

        $event = new ToolCallRequested($toolCall, $definition);
        $this->eventDispatcher->dispatch($event);

        if ($event->isDenied()) {
            return new ToolResult($toolCall, $event->getDenialReason() ?? 'Tool execution denied.');
        }

        if ($event->hasResult()) {
            return $event->getResult();
        }

        // there is no real PHP instance behind an MCP tool call — the sentinel stands in for it,
        // exactly as its ExecutionReference already does in the tool's own definition
        $tool = new McpToolProxy();
        $arguments = $toolCall->getArguments();
        $this->eventDispatcher->dispatch(new ToolCallArgumentsResolved($tool, $definition, $arguments));

        try {
            $callResult = $this->pool->for($resolved['source'])->call($resolved['raw'], $arguments);
            $result = new ToolResult($toolCall, $this->render($callResult));
            if ($callResult->isError) {
                // the server's own words stay out of the log: they may echo what the user asked
                $this->logger?->warning('An MCP server reported a tool error.', ['tool' => $toolCall->getName(), 'result_length' => \strlen($result->getResult() ?? '')]);
            }

            $this->eventDispatcher->dispatch(new ToolCallSucceeded($tool, $definition, $arguments, $result));

            return $result;
        } catch (McpException $e) {
            $this->eventDispatcher->dispatch(new ToolCallFailed($tool, $definition, $arguments, $e));

            if ($e->isAuthRequired()) {
                $this->logger?->info('An MCP tool call needs the user to sign in to the connector.', ['tool' => $toolCall->getName()]);
                $this->authNotifier->notify($resolved['source']);

                // a result, not an exception: the model has nothing to retry until the user signs in
                return new ToolResult($toolCall, \sprintf('The "%s" connector needs the user to sign in. They have been asked to; do not call it again until they have.', $resolved['source']->getLabel()));
            }

            // App\Ai\Toolbox\ExplainingToolbox (the outer decorator) unwraps exactly this
            // exception to explain the failure to the model instead of aborting the turn
            throw ToolExecutionException::executionFailed($toolCall, $e);
        }
    }

    private function render(CallToolResult $result): string
    {
        $rendered = implode("\n\n", array_map($this->renderContent(...), $result->content));

        if (!$result->isError) {
            return $rendered;
        }

        // an MCP CallToolResult with isError: true is an application-level failure the tool wants
        // the model to read and react to, not a transport error — never thrown as an exception
        return \sprintf('Tool call failed: %s', '' !== $rendered ? $rendered : 'no further detail was given.');
    }

    private function renderContent(mixed $content): string
    {
        return match (true) {
            $content instanceof TextContent => (string) $content->text,
            $content instanceof ImageContent => \sprintf('[image: %s, %d bytes base64]', $content->mimeType, \strlen($content->data)),
            $content instanceof AudioContent => \sprintf('[audio: %s, %d bytes base64]', $content->mimeType, \strlen($content->data)),
            $content instanceof ResourceLink => \sprintf('[resource link: %s (%s)]', $content->uri, $content->name),
            $content instanceof EmbeddedResource => $content->resource instanceof TextResourceContents
                ? $content->resource->text
                : \sprintf('[embedded resource: %s, %s]', $content->resource->uri, $content->resource->mimeType ?? 'unknown type'),
            default => \sprintf('[unsupported content type: %s]', $content::class),
        };
    }
}
