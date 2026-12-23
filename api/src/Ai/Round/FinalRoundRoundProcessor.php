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

namespace App\Ai\Round;

use App\Ai\Round\Attribute\AsRoundProcessor;
use App\Ai\Subagent\SubagentScope;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Once the turn has spent advanced.max_tool_calls rounds, the next tool call would make the vendor
 * Runner throw MaxIterationsExceededException and the whole turn (every tokens it re-sent) would
 * end as an error with nothing delivered. Withholding the tools on that round makes the model
 * write its answer from what it has gathered instead. A sub-task has its own budget.
 *
 * Priority -66: after every other tool filter, so it always has the last word; before the context
 * budget (-70) counts the request.
 */
#[AsRoundProcessor(priority: -66)]
final readonly class FinalRoundRoundProcessor implements RoundProcessorInterface
{
    public const string FINAL_ANSWER_REQUEST = 'You have used all the tool calls this turn allows. Do not call any more tools: write the final answer now from what you have gathered, and say what you could not cover.';

    public function __construct(
        private SubagentScope $scope,
        private LoggerInterface $logger,
        #[Autowire('%env(int:ada:ADA_MAX_TOOL_CALLS)%')]
        private int $maxToolCalls,
    ) {
    }

    public function process(Round $round): void
    {
        if ($this->scope->isActive()) {
            return;
        }

        $bag = $round->getMessageBag();
        $rounds = 0;
        foreach ($bag->getMessages() as $message) {
            if ($message instanceof AssistantMessage && $message->hasToolCalls()) {
                ++$rounds;
            }
        }

        if ($rounds < $this->maxToolCalls) {
            return;
        }

        $this->logger->warning('Tool-call budget spent; asking for the final answer without tools.', [
            'rounds' => $rounds,
            'max_tool_calls' => $this->maxToolCalls,
        ]);

        self::askForFinalAnswer($round);
    }

    /**
     * Shared with every guard that leaves the model nothing to call; the request is not repeated
     * when the previous guard already made it on this round.
     */
    public static function askForFinalAnswer(Round $round): void
    {
        $options = $round->getOptions();
        unset($options['tools'], $options['tool_choice']);
        $round->setOptions($options);

        $bag = $round->getMessageBag();
        $messages = $bag->getMessages();
        $last = end($messages);
        if ($last instanceof UserMessage && self::FINAL_ANSWER_REQUEST === $last->asText()) {
            return;
        }

        $bag->add(Message::ofUser(self::FINAL_ANSWER_REQUEST));
    }
}
