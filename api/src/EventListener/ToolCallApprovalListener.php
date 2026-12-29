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
use App\Ai\Event\ToolApprovalRequested;
use App\Ai\Subagent\SubagentScope;
use App\Entity\Conversation;
use App\Entity\ToolApprovalRequest;
use App\Enum\ApprovalStatus;
use App\Enum\PolicyDecision;
use App\Mcp\McpCatalog;
use App\Mercure\ConversationEventPublisher;
use App\Repository\ToolApprovalRequestRepository;
use App\Tool\Policy\ToolPolicy;
use App\Tool\Support\ToolMetadata;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

// runs inside a Messenger worker (no HTTP session): use ConversationContext, not app.user/flash/csrf.
#[AsEventListener]
final readonly class ToolCallApprovalListener
{
    // what a call is told when another call of the same tool already waits for the user: no approval is
    // asked for this one, so a turn that goes on after the decision must be told to make it again
    // (App\Ai\History\ApprovalResumption)
    public const string SET_ASIDE = 'Waiting for user confirmation. Do not retry this action.';

    // how the result of a call that waits for its approval starts: what App\Ai\History\ApprovalResumption recognises it by
    public const string WAITING = 'Awaiting user confirmation.';

    public function __construct(
        private ConversationContext $conversationContext,
        private SubagentScope $subagentScope,
        private ToolPolicy $toolPolicy,
        private ToolApprovalRequestRepository $repository,
        private EntityManagerInterface $entityManager,
        private ConversationEventPublisher $streamPublisher,
        private McpCatalog $mcpCatalog,
        private LoggerInterface $logger,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function __invoke(ToolCallRequested $event): void
    {
        $conversation = $this->conversationContext->get();

        if (null === $conversation) {
            $this->logger->warning('A tool call was refused: there is no conversation in the context.', ['tool' => $event->getToolCall()->getName()]);
            $event->deny('Tool execution requires a conversation context.');

            return;
        }

        $toolCall = $event->getToolCall();
        $decision = $this->toolPolicy->decide($toolCall, $event->getDefinition());

        if ($this->subagentScope->isActive()) {
            // defense in depth on top of McpCatalog::entries(), which lends a delegated sub-task only the
            // device tools of UserDevice::allowsInSubtask(): any other device call is not in the
            // catalog's index, whatever ToolPolicy decided, because a sub-agent has nobody to ask
            // should that decision turn out to be wrong.
            if (str_starts_with($toolCall->getName(), 'device_') && null === $this->mcpCatalog->resolve($toolCall->getName())) {
                $event->deny('This device tool is not available inside a delegated sub-task.');

                return;
            }

            // a delegated sub-task has nobody to ask and no bubble to ask in, so anything the
            // sub-agent's tool filter let through that is not plainly allowed (web_fetch with a
            // non-GET method is the one case it cannot see) is denied outright: no approval row, no
            // publication. Checked before the scheduled-channel shortcut below, which would
            // otherwise pre-authorise that same call for a sub-agent running inside a scheduled task.
            if (PolicyDecision::ALLOW !== $decision) {
                $event->deny('Not available inside a delegated sub-task: this action requires user approval. Report back; the main agent must perform it.');

                return;
            }
        }

        // scheduled-task channels are pre-authorised: the user approved the task at creation time
        if ($conversation->isScheduled()) {
            return;
        }

        if (PolicyDecision::ALLOW === $decision) {
            return;
        }

        if (PolicyDecision::DENY === $decision) {
            $this->logger->warning('A tool call was refused by policy.', ['tool' => $event->getToolCall()->getName(), 'conversation_id' => $conversation->getId()]);
            $event->deny('This action is disabled by policy.');

            return;
        }

        $toolName = $toolCall->getName();
        $conversationId = $conversation->getId();
        $owner = $conversation->getOwner();

        if (null === $conversationId || null === $owner) {
            $event->deny('Tool execution requires an authenticated user in an identified conversation.');

            return;
        }

        $ownerId = $owner->getId();
        \assert(null !== $ownerId);

        $activeApproval = $this->repository->findActiveApproval($conversation, $toolName);
        if (null !== $activeApproval) {
            // a sticky grant (App\Tool\Support\ToolMetadata::$sticky, or the user's own "Approve
            // for this conversation") is deliberately tool-wide, not argument-scoped — that is the
            // whole point of "remembered for the rest of the conversation" (e.g. approving
            // schedule_create once and then creating several different tasks without being asked
            // again). Only a one-shot approval is bound to the exact call the user saw.
            if ($activeApproval->isRememberForConversation()) {
                return;
            }

            // a one-shot grant authorizes exactly the arguments the user was shown, never a
            // different call that merely shares the tool name — otherwise "approve", followed by
            // the resubmitted turn re-emitting the same tool with different arguments (a changed
            // file path, a different recipient), would still read as approved. The grant is
            // consumed either way: a mismatched one-shot approval must not linger to be replayed
            // against some later call either.
            $activeApproval->setConsumed(true);
            $this->entityManager->flush();

            if (self::argumentsMatch($activeApproval->getArguments(), $toolCall->getArguments())) {
                return;
            }

            $this->logger->warning('A one-shot approval did not match the arguments of the replayed call; it was consumed and the call must be approved again.', [
                'tool' => $toolName,
                'conversation_id' => $conversationId,
                'owner_id' => $ownerId,
            ]);
        }

        if ($this->isDeclined($conversation, $toolName, $toolCall->getArguments())) {
            $this->logger->info('A tool call was refused: the user already declined it.', ['tool' => $toolName, 'conversation_id' => $conversationId]);
            $event->deny('The user declined this action.');

            return;
        }

        if (null !== $this->repository->findPending($conversation, $toolName)) {
            $event->deny(self::SET_ASIDE);

            return;
        }

        $request = (new ToolApprovalRequest())
            ->setConversation($conversation)
            ->setToolName($toolName)
            // a translation key; the template translates it
            ->setToolLabel(ToolMetadata::fromTool($event->getDefinition())->label)
            ->setArgumentsSummary($this->formatArguments($toolCall->getArguments()))
            ->setArguments($toolCall->getArguments())
            ->setStatus(ApprovalStatus::PENDING);

        $this->entityManager->persist($request);
        $this->entityManager->flush();

        $this->streamPublisher->publishToolApprovalRequest($ownerId, $conversationId, $request);
        $this->eventDispatcher->dispatch(new ToolApprovalRequested((int) $request->getId(), $conversationId));

        $this->logger->info('Tool approval requested from the user.', [
            'tool' => $toolName,
            'conversation_id' => $conversationId,
            'owner_id' => $ownerId,
            'approval_id' => $request->getId(),
        ]);

        $event->deny(self::WAITING.' Stop here — do not retry this action or generate any further output; wait for the user to respond to the approval prompt.');
    }

    /**
     * A refusal covers the call the user saw: a different call of the same tool is asked again, so
     * a declined `shell_run` does not forbid every later command. A row with no stored arguments
     * (persisted before they were kept) can never be proven different — it blocks, like everything
     * else here fails closed.
     *
     * @param array<string, mixed> $arguments
     */
    private function isDeclined(Conversation $conversation, string $toolName, array $arguments): bool
    {
        foreach ($this->repository->findDenied($conversation, $toolName) as $denied) {
            $stored = $denied->getArguments();
            if (null === $stored || self::argumentsMatch($stored, $arguments)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A stored `null` (a row persisted before ToolApprovalRequest::$arguments existed) can never
     * be proven to match — fail closed, the same direction as everything else here.
     *
     * @param ?array<string, mixed> $stored
     * @param array<string, mixed>  $current
     */
    private static function argumentsMatch(?array $stored, array $current): bool
    {
        return null !== $stored && self::canonicalize($stored) === self::canonicalize($current);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function canonicalize(array $arguments): string
    {
        self::sortRecursively($arguments);

        return (string) json_encode($arguments, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private static function sortRecursively(array &$value): void
    {
        ksort($value);
        foreach ($value as &$item) {
            if (\is_array($item)) {
                self::sortRecursively($item);
            }
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function formatArguments(array $arguments): ?string
    {
        if ([] === $arguments) {
            return null;
        }

        $parts = [];
        foreach ($arguments as $key => $value) {
            if (\is_array($value)) {
                $str = (string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
            } elseif (\is_bool($value)) {
                $str = $value ? 'true' : 'false';
            } else {
                $str = (string) $value;
            }

            if (mb_strlen($str) > 200) {
                $str = mb_substr($str, 0, 200).'…';
            }

            $parts[] = $key.': '.($str ?: '—');
        }

        return implode("\n", $parts);
    }
}
