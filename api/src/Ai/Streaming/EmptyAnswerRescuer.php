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

namespace App\Ai\Streaming;

use App\Ai\Reasoning\ThinkTagFilter;
use App\Ai\Round\FinalRoundRoundProcessor;
use App\Ai\Round\Round;
use App\Ai\Tier\Tier;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/**
 * A turn that ran tools and then ended with no text at all has still gathered everything it needs:
 * one more completion, without tools and asked outright for the answer, usually writes it. Not
 * routed through the agent, whose input processors would rebuild the prompt around a transcript
 * that already carries it.
 */
class EmptyAnswerRescuer
{
    public function __construct(
        #[AutowireLocator('ai.platform', indexAttribute: 'name')]
        private readonly ContainerInterface $platforms,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $callOptions the turn's own call options, streaming ones included
     *
     * @return string the answer, '' when the model had nothing more to say or the call failed
     */
    public function rescue(Tier $tier, MessageBag $transcript, array $callOptions): string
    {
        // a non-streamed request: stream_options is only valid next to "stream"
        unset($callOptions['stream'], $callOptions['stream_options']);

        $round = new Round($tier->model, $transcript, $callOptions);
        FinalRoundRoundProcessor::askForFinalAnswer($round);

        try {
            $text = $this->platforms->get('generic.'.$tier->platform)
                ->invoke($tier->model, $transcript, $round->getOptions())
                ->asText();
        } catch (\Throwable $e) {
            $this->logger->warning('The final-answer request after an empty turn failed.', [
                'model_tier' => $tier->name,
                'error_class' => $e::class,
                'error' => $e->getMessage(),
            ]);

            return '';
        }

        return trim(ThinkTagFilter::splitCompleteText(trim($text))['text']);
    }
}
