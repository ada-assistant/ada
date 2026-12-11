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

use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionException;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\DependencyInjection\Attribute\AsTagDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Replaces the vendor FaultTolerantToolbox (disabled in AdaExtension): same contract — a failed
 * call becomes a tool result instead of aborting the run — but the model is told *why* it failed.
 * The vendor reports every failure as a bare "An error occurred while executing tool x", which
 * gives the model nothing to correct, so it repeats the identical broken call until
 * max_tool_calls and burns the provider rate limit on a single bad argument.
 *
 * On the success path it also caps the result size: this is the one chokepoint that sees every
 * tool's output, so it's the global net above the per-tool
 * caps (web_fetch, rss, …) for a tool that forgot to bound itself.
 *
 * Wraps every agent toolbox, outermost: McpToolbox declares itself within this one, so an MCP
 * tool's failure is explained and its result capped like any other.
 */
#[AsTagDecorator('ai.toolbox', onInvalid: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)]
final readonly class ExplainingToolbox implements ToolboxInterface
{
    private const MAX_REASON_LENGTH = 500;

    // above the largest per-tool cap (web_fetch's 15k chars): a filter of last resort, not a
    // budget — App\Ai\Round\ContextBudgetRoundProcessor handles the bag as a whole
    private const int MAX_RESULT_LENGTH = 20_000;

    public function __construct(
        #[AutowireDecorated]
        private ToolboxInterface $inner,
        private ToolResultConverter $converter = new ToolResultConverter(),
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function getTools(): array
    {
        return $this->inner->getTools();
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        return $this->cap($this->run($toolCall));
    }

    private function run(ToolCall $toolCall): ToolResult
    {
        try {
            return $this->inner->execute($toolCall);
        } catch (ToolExecutionException $e) {
            return new ToolResult($toolCall, $this->explain($toolCall, $e->getPrevious()));
        } catch (ToolExecutionExceptionInterface $e) {
            // the tool picked its own wording for the model — keep it verbatim
            return new ToolResult($toolCall, $e->getToolCallResult());
        } catch (ToolNotFoundException) {
            // the model invented a tool name (or kept one that was gated out of this round)
            $this->logger?->warning('The model called a tool that does not exist.', ['tool' => $toolCall->getName()]);

            $names = array_map(static fn (Tool $metadata) => $metadata->getName(), $this->getTools());

            return new ToolResult($toolCall, \sprintf('Tool "%s" was not found, please use one of these: %s', $toolCall->getName(), implode(', ', $names)));
        }
    }

    private function cap(ToolResult $result): ToolResult
    {
        $value = $result->getResult();

        // fast path: every Ada tool already returns a ToolOutput::encode() string under the cap
        if (null === $value || (\is_string($value) && mb_strlen($value) <= self::MAX_RESULT_LENGTH)) {
            return $result;
        }

        // measure through the same converter AgentProcessor uses, so the length capped here is
        // the length the model actually receives — an array/object result would otherwise be
        // measured wrong (or not at all)
        try {
            $text = $this->converter->convert($result);
        } catch (\Throwable $e) {
            $this->logger?->warning('A tool result could not be measured, so its size is not capped.', ['tool' => $result->getToolCall()->getName(), 'exception' => $e]);

            return $result;
        }

        if (null === $text || mb_strlen($text) <= self::MAX_RESULT_LENGTH) {
            return $result;
        }

        $this->logger?->info('A tool result was truncated.', [
            'tool' => $result->getToolCall()->getName(),
            'length' => mb_strlen($text),
            'cap' => self::MAX_RESULT_LENGTH,
        ]);

        $capped = \sprintf(
            "%s\n\n[Truncated: tool \"%s\" returned %d characters, only the first %d are shown. Do not re-issue the identical call — narrow the arguments (a more specific query, a smaller limit or page) if you need the rest.]",
            mb_substr($text, 0, self::MAX_RESULT_LENGTH),
            $result->getToolCall()->getName(),
            mb_strlen($text),
            self::MAX_RESULT_LENGTH,
        );

        return new ToolResult($result->getToolCall(), $capped, $result->getSources());
    }

    private function explain(ToolCall $toolCall, ?\Throwable $cause): string
    {
        $reason = trim($cause?->getMessage() ?? '');
        if ('' === $reason) {
            $reason = null !== $cause ? $cause::class : 'unknown error';
        }

        if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            $reason = mb_substr($reason, 0, self::MAX_REASON_LENGTH).'…';
        }

        return \sprintf(
            'Tool "%s" failed: %s. Do not repeat the identical call — fix the arguments, use another tool, or tell the user this step failed.',
            $toolCall->getName(),
            rtrim($reason, '.'),
        );
    }
}
