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

namespace App\Ai\Context;

use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Rough token accounting for a MessageBag. Deliberately pessimistic: a low chars-per-token
 * ratio makes us elide slightly too early, which costs a little quality; underestimating costs
 * a hard 400 from the provider mid-run — see App\Ai\Round\ContextBudgetRoundProcessor.
 */
final readonly class TokenEstimator
{
    // real ratio is ~3.5-4 for FR/EN prose, lower for JSON/code — round down
    private const int CHARS_PER_TOKEN = 3;

    // role/delimiter framing the provider adds around every message
    private const int MESSAGE_OVERHEAD_TOKENS = 4;

    // images/audio/documents: unknowable from here, assume expensive
    private const int OPAQUE_CONTENT_TOKENS = 800;

    // fallback for a tool definition that cannot be measured, i.e. one still expressed as a bare
    // name because the toolbox processor has not resolved it yet — see estimateTools()
    public const int TOOL_DEFINITION_TOKENS = 120;

    public function estimateBag(MessageBag $bag): int
    {
        $total = 0;
        foreach ($bag->getMessages() as $message) {
            $total += $this->estimateMessage($message);
        }

        return $total;
    }

    /**
     * Tool definitions ride alongside the bag in the same request. Measured rather than charged a
     * flat rate: the spread between a bare `schedule_list` and a `schedule_create` with five
     * documented parameters is a factor of nine, and a flat rate set for the former underestimates
     * a toolset by more than half — the one direction this estimator must never err in.
     *
     * @param mixed $tools $options['tools'], whatever stage of resolution it is in
     */
    public function estimateTools(mixed $tools): int
    {
        if (!\is_array($tools)) {
            return 0;
        }

        $total = 0;
        foreach ($tools as $tool) {
            $total += $tool instanceof Tool
                ? $this->fromChars(
                    mb_strlen($tool->getName())
                    + mb_strlen($tool->getDescription())
                    + mb_strlen(json_encode($tool->getParameters() ?? [], \JSON_THROW_ON_ERROR)),
                )
                : self::TOOL_DEFINITION_TOKENS;
        }

        return $total;
    }

    public function estimateMessage(MessageInterface $message): int
    {
        if ($message instanceof SystemMessage) {
            return $this->fromChars(mb_strlen((string) $message->getContent()));
        }

        $tokens = self::MESSAGE_OVERHEAD_TOKENS;

        if ($message instanceof ToolCallMessage) {
            $tokens += $this->toolCallTokens($message->getToolCall());
        }

        if ($message instanceof UserMessage || $message instanceof AssistantMessage || $message instanceof ToolCallMessage) {
            foreach ($message->getContent() as $content) {
                $tokens += $this->estimateContent($content);
            }
        }

        return $tokens;
    }

    private function estimateContent(ContentInterface $content): int
    {
        return match (true) {
            $content instanceof Text => $this->fromChars(mb_strlen($content->getText())),
            $content instanceof Thinking => $this->fromChars(mb_strlen($content->getContent())),
            $content instanceof ToolCall => $this->toolCallTokens($content),
            default => self::OPAQUE_CONTENT_TOKENS,
        };
    }

    public function fromChars(int $chars): int
    {
        return intdiv($chars, self::CHARS_PER_TOKEN) + 1;
    }

    private function toolCallTokens(ToolCall $toolCall): int
    {
        return $this->fromChars(mb_strlen($toolCall->getName()) + mb_strlen(json_encode($toolCall->getArguments(), \JSON_THROW_ON_ERROR)));
    }
}
