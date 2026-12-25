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

namespace App\Ai\Platform\Usage;

use Symfony\AI\Platform\Bridge\Anthropic\Claude;
use Symfony\AI\Platform\Bridge\Gemini\Gemini;
use Symfony\AI\Platform\Event\ResultEvent;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Makes two providers count like the others, where the count is produced: quota, estimated cost and the
 * context gauge all read "input tokens, of which so many came from the cache" and "output tokens,
 * thinking included". Anthropic reports its input without what the cache served or stored; Gemini reports
 * its thinking apart from its output.
 */
#[AsEventListener]
final class InclusiveUsageListener
{
    public function __invoke(ResultEvent $event): void
    {
        $normalize = match (true) {
            $event->getModel() instanceof Claude => self::anthropic(...),
            $event->getModel() instanceof Gemini => self::gemini(...),
            default => null,
        };
        if (null === $normalize) {
            return;
        }

        // swapped here, before the provider registers its own callbacks on the result it hands out
        $deferred = $event->getDeferredResult();
        $event->setDeferredResult(new DeferredResult(new NormalizedUsageConverter($deferred->getResultConverter(), $normalize), $deferred->getRawResult(), $event->getOptions()));
    }

    public static function anthropic(TokenUsageInterface $usage): TokenUsage
    {
        $read = $usage->getCacheReadTokens();
        $written = $usage->getCacheCreationTokens();

        return new TokenUsage(
            promptTokens: null === $usage->getPromptTokens() && null === $read && null === $written ? null : ($usage->getPromptTokens() ?? 0) + ($read ?? 0) + ($written ?? 0),
            completionTokens: $usage->getCompletionTokens(),
            thinkingTokens: $usage->getThinkingTokens(),
            toolTokens: $usage->getToolTokens(),
            cachedTokens: $read,
            cacheCreationTokens: $written,
            cacheReadTokens: $read,
            model: $usage->getModel(),
        );
    }

    public static function gemini(TokenUsageInterface $usage): TokenUsage
    {
        $thinking = $usage->getThinkingTokens();

        return new TokenUsage(
            promptTokens: $usage->getPromptTokens(),
            completionTokens: null === $usage->getCompletionTokens() && null === $thinking ? null : ($usage->getCompletionTokens() ?? 0) + ($thinking ?? 0),
            thinkingTokens: $thinking,
            toolTokens: $usage->getToolTokens(),
            cachedTokens: $usage->getCachedTokens(),
            totalTokens: $usage->getTotalTokens(),
            model: $usage->getModel(),
        );
    }
}
