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

namespace App\Ai\History;

use App\Entity\Conversation;
use App\Entity\ToolApprovalRequest;
use App\Enum\ApprovalStatus;
use App\EventListener\ToolCallApprovalListener;
use App\Repository\ChatMessageRepository;
use App\Repository\ToolApprovalRequestRepository;
use Symfony\AI\Platform\Message\ToolCallMessage;

/**
 * A turn that stopped on an approval goes on from where it stopped. The decision used to re-run
 * the user's message after everything the turn had left (its calls, its "I am waiting" sentence):
 * the model read its own request twice and often did the work over. Here the interrupted turn is
 * put back as it was, its waiting sentence dropped and the answer of the call that waited replaced
 * by the decision: the approved call is run in its place (ApprovedCallRunner) and the model reads its
 * result, or goes on without it when it was declined.
 *
 * Null whenever that cannot be done exactly — nothing kept of the turn (it wrote no text), rounds
 * that may not be replayed (another provider, a native OpenAI model, private data on a public
 * tier), a call that cannot be found: the turn is then re-run the way it always was.
 */
final readonly class ApprovalResumption
{
    // only read by the model if the call could not be run in its place (ApprovedCallRunner)
    private const string APPROVED = 'The user approved this action. Call it again now, with exactly the same arguments: it will run.';
    private const string DECLINED = 'The user declined this action. Do not call it again: go on without it, or say what could not be done.';
    private const string NOT_RUN = 'This action was not run: another one was waiting for the user. Call it again now if it is still needed.';

    public function __construct(
        private ChatMessageRepository $chatMessages,
        private ToolApprovalRequestRepository $approvals,
        private ToolRoundReplayPolicy $replayPolicy,
    ) {
    }

    public function prepare(Conversation $conversation, int $userMessageId, int $approvalId): ?ResumedTurn
    {
        $approval = $this->approvals->find($approvalId);
        if (!$approval instanceof ToolApprovalRequest || $approval->getConversation() !== $conversation || ApprovalStatus::PENDING === $approval->getStatus()) {
            return null;
        }

        // exactly one answer since the user's message: the turn that waits. Anything else is a state this does not rebuild
        $responses = $this->chatMessages->findResponsesAfter($conversation, $userMessageId);
        if (1 !== \count($responses) || $responses[0]->isError() || !$this->replayPolicy->allows($responses[0], $conversation)) {
            return null;
        }

        $row = $responses[0];
        $callId = null;
        $rounds = self::withDecision(ToolRounds::decode($row->getToolRounds()), $approval, $callId);
        if (null === $rounds) {
            return null;
        }

        $sources = ToolRounds::decodeSources($row->getToolRounds());
        $messages = ToolRounds::toMessages($rounds, $sources);
        if (ApprovalStatus::APPROVED !== $approval->getStatus()) {
            return new ResumedTurn($row, $messages, $sources);
        }

        // the last result standing for the approved call: the one ApprovedCallRunner replaces
        $waiting = null;
        foreach ($messages as $message) {
            if ($message instanceof ToolCallMessage && $message->getToolCall()->getId() === $callId) {
                $waiting = $message;
            }
        }

        return new ResumedTurn($row, $messages, $sources, $waiting?->getToolCall(), $waiting);
    }

    /**
     * The approved call ran and the turn then left no answer (the provider failed, the user stopped it):
     * the row that waited now holds what the call answered, so that the next attempt reads it instead of
     * "waiting for the user" and does not make the call a second time.
     */
    public function keepResult(ResumedTurn $turn, string $result): void
    {
        if (null === $turn->approvedCall) {
            return;
        }

        $rounds = ToolRounds::decode($turn->row->getToolRounds());
        foreach ($rounds as $r => $round) {
            foreach ($round['results'] as $i => $stored) {
                if ($stored['id'] === $turn->approvedCall->getId()) {
                    $rounds[$r]['results'][$i]['content'] = $result;
                }
            }
        }

        $turn->row->setToolRounds(ToolRounds::encode($rounds, ToolRounds::decodeSources($turn->row->getToolRounds())));
    }

    /**
     * @param list<array{calls: list<array{id: string, name: string, arguments: array<string, mixed>, signature?: string}>, results: list<array{id: string, content: string}>}> $rounds
     *
     * @return list<array{calls: list<array{id: string, name: string, arguments: array<string, mixed>, signature?: string}>, results: list<array{id: string, content: string}>}>|null null when the last round does not hold the call that waited
     */
    private static function withDecision(array $rounds, ToolApprovalRequest $approval, ?string &$callId): ?array
    {
        $last = array_key_last($rounds);
        if (null === $last) {
            return null;
        }

        $decision = ApprovalStatus::APPROVED === $approval->getStatus() ? self::APPROVED : self::DECLINED;
        $found = false;
        foreach ($rounds[$last]['calls'] as $call) {
            if ($call['name'] !== $approval->getToolName() || self::canonical($call['arguments']) !== self::canonical($approval->getArguments() ?? [])) {
                continue;
            }

            foreach ($rounds[$last]['results'] as $index => $result) {
                // only a call that still waits: one that already holds its result ran, and is never run again
                if ($result['id'] === $call['id'] && !$found && str_starts_with($result['content'], ToolCallApprovalListener::WAITING)) {
                    $rounds[$last]['results'][$index]['content'] = $decision;
                    $callId = $call['id'];
                    $found = true;
                }
            }
        }

        if (!$found) {
            return null;
        }

        // a call set aside while this one waited was never asked about: left as it is, the model would wait for a decision nobody is asked for
        foreach ($rounds[$last]['results'] as $index => $result) {
            if (ToolCallApprovalListener::SET_ASIDE === $result['content']) {
                $rounds[$last]['results'][$index]['content'] = self::NOT_RUN;
            }
        }

        return $rounds;
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    private static function canonical(array $arguments): string
    {
        self::sort($arguments);

        return (string) json_encode($arguments, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private static function sort(array &$value): void
    {
        ksort($value);
        foreach ($value as &$item) {
            if (\is_array($item)) {
                self::sort($item);
            }
        }
    }
}
