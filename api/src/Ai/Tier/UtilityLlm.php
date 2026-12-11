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

namespace App\Ai\Tier;

use App\Ai\Reasoning\ThinkTagFilter;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformInterface;

/**
 * One-shot, non-streaming LLM for short internal tasks (conversation titles, memory folds).
 * Runs on the config.json model named by "advanced.utility.model" (or the default tier's own
 * model when none is); platform + model are wired by AdaUtilityModelPass.
 */
readonly class UtilityLlm
{
    /**
     * @param array<string, mixed> $options per-model call options from config.json
     */
    public function __construct(
        private ?PlatformInterface $platform,
        private ?string $model,
        private array $options = [],
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param int|null             $maxTokens Optional cap on the response length in tokens
     * @param string|null          $system    Optional system message, prepended to the bag
     * @param array<string, mixed> $options   Per-call overrides of the model's own options
     */
    public function invoke(string $prompt, ?int $maxTokens = null, ?string $system = null, array $options = []): string
    {
        if (null === $this->platform || null === $this->model) {
            throw new \RuntimeException('No model is configured for internal tasks. Add at least one entry to "agents" in config.json, or set "advanced.utility.model" in config.json, then run "bin/console cache:clear".');
        }

        // system first: the vendor normalizer serializes the bag in insertion order
        $messages = null !== $system && '' !== trim($system)
            ? new MessageBag(Message::forSystem($system), Message::ofUser($prompt))
            : new MessageBag(Message::ofUser($prompt));

        // model options < per-call overrides < the caller's cap. The middle layer is what lets one
        // task pin a temperature — memory extraction wants 0, it is selection and not writing —
        // without dragging the three other users of this model along with it. array_merge and not
        // +, or the model's own value would win. The cap comes last because it is a deliberate
        // app-level constraint for a short internal task, not a tuning default.
        $callOptions = array_merge($this->options, $options);
        if (null !== $maxTokens) {
            $callOptions['max_tokens'] = $maxTokens;
        }

        // best-effort enrichment only: a null/empty completion makes the vendor converter throw in asText(); swallow and degrade to empty
        try {
            $text = $this->platform->invoke($this->model, $messages, $callOptions)->asText();
        } catch (\Throwable $e) {
            $this->logger?->warning('The utility model returned no usable text; falling back to an empty response.', [
                'exception' => $e,
            ]);

            return '';
        }

        // a model that inlines its chain of thought in <think> tags would otherwise turn it into
        // the conversation title or the memory fold; an unterminated block yields '' and the
        // callers already degrade cleanly (title falls back to the user message, a fold no-ops)
        $split = ThinkTagFilter::splitCompleteText(trim($text));
        $answer = trim($split['text']);

        // the callers only ever see '' and report it as "the call may have failed", which sends you
        // reading network logs when nothing was wrong with the network. raw_chars is what separates
        // the two ways to get here: 0 means the endpoint itself returned an empty completion (a
        // reasoning model whose trace went to reasoning_content, which the non-streaming converter
        // does not read, and whose answer never came), anything else means the think-tag split ate
        // the whole body. Both are fixed in config.json, on the model's own options.
        if ('' === $answer) {
            $reasoning = trim($split['reasoning']);

            $this->logger?->warning(
                '' !== $reasoning
                    ? 'The utility model spent its whole budget reasoning and produced no answer; switch reasoning off for this model in config.json.'
                    : 'The utility model returned an empty completion; if it is a reasoning model, switch reasoning off for it in config.json.',
                [
                    'model' => $this->model,
                    'max_tokens' => $callOptions['max_tokens'] ?? null,
                    'raw_chars' => mb_strlen($text),
                    'reasoning_chars' => mb_strlen($reasoning),
                ],
            );
        }

        return $answer;
    }
}
