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

namespace App\Tests\Ai\History;

use App\Ai\AgentFactory;
use App\Ai\ConversationRunner;
use App\Ai\History\ApprovedCallRunner;
use App\Ai\History\ToolRounds;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\ScheduledTask;
use App\Entity\ToolApprovalRequest;
use App\Entity\User;
use App\Enum\ApprovalStatus;
use App\EventListener\ToolCallApprovalListener;
use App\Factory\UserFactory;
use App\Message\UserMessage;
use App\Tests\Double\StubAgentFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result as UpdateResult;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage as AiUserMessage;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The whole path of a decision: what the model is sent when the turn goes on, and what is left in
 * the conversation afterwards.
 */
#[ResetDatabase]
final class ApprovalResumptionKernelTest extends KernelTestCase
{
    private const array ARGUMENTS = ['path' => 'calc.php', 'old_string' => 'a - b', 'new_string' => 'a + b'];

    /** @var list<array{string, string, array<string, mixed>}> the calls run in the model's place */
    private array $executed = [];

    public function testAnApprovedCallGoesOnFromWhereTheTurnStopped(): void
    {
        [$conversation, $user, $question, $waiting, $approval] = $this->aTurnWaitingForAnApproval(ApprovalStatus::APPROVED);
        $sent = $this->runWith($conversation, $user, new UserMessage('Fix the bug', (int) $conversation->getId(), $user->getId(), $question->getId(), $approval->getId()));

        // the request once, then the turn as it was: no waiting sentence, no second copy of the request
        self::assertSame(['user', 'assistant', 'tool', 'tool'], array_map(static fn ($m): string => $m->getRole()->value, $sent));
        self::assertSame(1, \count(array_filter($sent, static fn ($m): bool => $m instanceof AiUserMessage)));
        \assert($sent[2] instanceof ToolCallMessage && $sent[3] instanceof ToolCallMessage);
        self::assertSame('<?php // calc', $sent[2]->asText());
        // the approved call was run in the model's place: it reads the result, it is not asked to call again
        self::assertSame('edited calc.php', $sent[3]->asText());
        self::assertSame([['c2', 'fs_edit', self::ARGUMENTS]], $this->executed);
        self::assertStringNotContainsString('Awaiting user confirmation', implode(' ', array_map(static fn ($m): string => $m instanceof ToolCallMessage ? (string) $m->asText() : '', $sent)));

        // one answer holds the whole turn, the calls made before the approval included
        $rows = $this->answersOf($conversation);
        self::assertCount(1, $rows);
        self::assertNotSame($waiting->getId(), $rows[0]->getId());
        self::assertSame('Fixed.', $rows[0]->getContent());
        $rounds = ToolRounds::decode($rows[0]->getToolRounds());
        self::assertSame(['fs_read', 'fs_edit'], array_column($rounds[0]['calls'], 'name'));
        self::assertSame(['<?php // calc', 'edited calc.php'], array_column($rounds[0]['results'], 'content'));
        self::assertSame([['index' => 1, 'reference' => 'calc.php', 'name' => 'calc.php', 'host' => '']], ToolRounds::decodeSources($rows[0]->getToolRounds()));
    }

    public function testTheRealToolboxRunsTheApprovedCallOnceAndSpendsTheApproval(): void
    {
        $arguments = ['title' => 'Morning brief', 'prompt' => 'Say hello.', 'cron' => '0 9 * * *'];
        [$conversation, $user, $question, $waiting, $approval] = $this->aTurnWaitingForAnApproval(ApprovalStatus::APPROVED);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $waiting->setToolRounds(ToolRounds::encode([[
            'calls' => [['id' => 'c1', 'name' => 'schedule_create', 'arguments' => $arguments]],
            'results' => [['id' => 'c1', 'content' => 'Awaiting user confirmation. Stop here.']],
        ]]));
        $approval->setToolName('schedule_create')->setArguments($arguments);
        $em->flush();

        $sent = $this->runWith($conversation, $user, new UserMessage('Fix the bug', (int) $conversation->getId(), $user->getId(), $question->getId(), $approval->getId()), realToolbox: true);

        \assert($sent[2] instanceof ToolCallMessage);
        self::assertStringNotContainsString('Awaiting user confirmation', (string) $sent[2]->asText());
        self::assertStringNotContainsString('approved this action', (string) $sent[2]->asText());
        $em->clear();
        self::assertCount(1, $em->getRepository(ScheduledTask::class)->findBy(['title' => 'Morning brief']), 'the task exists: the call ran, once, without the model making it again');
        self::assertTrue($em->getRepository(ToolApprovalRequest::class)->find($approval->getId())?->isConsumed());
    }

    public function testACallSetAsideWhileAnotherWaitedIsToldToComeBack(): void
    {
        [$conversation, $user, $question, $waiting, $approval] = $this->aTurnWaitingForAnApproval(ApprovalStatus::APPROVED);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        // two edits asked in one round: only the first got an approval card
        $waiting->setToolRounds(ToolRounds::encode([[
            'calls' => [['id' => 'c2', 'name' => 'fs_edit', 'arguments' => self::ARGUMENTS], ['id' => 'c3', 'name' => 'fs_edit', 'arguments' => ['path' => 'test.php']]],
            'results' => [['id' => 'c2', 'content' => 'Awaiting user confirmation. Stop here.'], ['id' => 'c3', 'content' => ToolCallApprovalListener::SET_ASIDE]],
        ]]));
        $em->flush();

        $sent = $this->runWith($conversation, $user, new UserMessage('Fix the bug', (int) $conversation->getId(), $user->getId(), $question->getId(), $approval->getId()));

        $results = array_values(array_map(static fn ($m): string => (string) $m->asText(), array_filter($sent, static fn ($m): bool => $m instanceof ToolCallMessage)));
        self::assertSame('edited calc.php', $results[0]);
        self::assertSame(['c2'], array_column($this->executed, 0), 'the call set aside was never approved: it is not run');
        self::assertStringContainsString('This action was not run', $results[1]);
        self::assertStringContainsString('Call it again now', $results[1]);
    }

    public function testADeclinedCallIsToldSoInPlaceOfTheWait(): void
    {
        [$conversation, $user, $question, , $approval] = $this->aTurnWaitingForAnApproval(ApprovalStatus::DENIED);
        $sent = $this->runWith($conversation, $user, new UserMessage('Fix the bug', (int) $conversation->getId(), $user->getId(), $question->getId(), $approval->getId()));

        \assert($sent[3] instanceof ToolCallMessage);
        self::assertStringContainsString('The user declined this action', (string) $sent[3]->asText());
        self::assertSame([], $this->executed);
    }

    public function testATurnThatCannotBeRebuiltIsRunTheWayItAlwaysWas(): void
    {
        // the call that waited is not the one the decision is about
        [$conversation, $user, $question, $waiting, $approval] = $this->aTurnWaitingForAnApproval(ApprovalStatus::APPROVED, ['path' => 'other.php']);
        $sent = $this->runWith($conversation, $user, new UserMessage('Fix the bug', (int) $conversation->getId(), $user->getId(), $question->getId(), $approval->getId()));

        self::assertSame('user', array_last($sent)?->getRole()->value);
        self::assertSame(2, \count(array_filter($sent, static fn ($m): bool => $m instanceof AiUserMessage)));
        self::assertSame([], $this->executed, 'nothing is run in the model\'s place when the turn is not rebuilt');
        self::assertContains($waiting->getId(), array_map(static fn (ChatMessage $row): ?int => $row->getId(), $this->answersOf($conversation)));
    }

    public function testAnOrdinaryTurnIsUntouched(): void
    {
        [$conversation, $user, $question] = $this->aTurnWaitingForAnApproval(ApprovalStatus::APPROVED);
        $sent = $this->runWith($conversation, $user, new UserMessage('Fix the bug', (int) $conversation->getId(), $user->getId(), $question->getId()));

        self::assertSame('user', array_last($sent)?->getRole()->value);
        self::assertCount(2, $this->answersOf($conversation));
    }

    /**
     * @param array<string, mixed>|null $approved the arguments the decision names, the waiting call's own by default
     *
     * @return array{Conversation, User, ChatMessage, ChatMessage, ToolApprovalRequest}
     */
    private function aTurnWaitingForAnApproval(ApprovalStatus $status, ?array $approved = null): array
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = UserFactory::createOne();
        $conversation = (new Conversation())->setOwner($user)->setModel('fast');
        $question = (new ChatMessage())->setConversation($conversation)->setRole('user')->setContent('Fix the bug');
        $waiting = (new ChatMessage())->setConversation($conversation)->setRole('assistant')->setContent('I need your approval to edit calc.php.')->setModel('fast')
            ->setToolRounds(ToolRounds::encode([[
                'calls' => [['id' => 'c1', 'name' => 'fs_read', 'arguments' => ['path' => 'calc.php']], ['id' => 'c2', 'name' => 'fs_edit', 'arguments' => self::ARGUMENTS]],
                'results' => [['id' => 'c1', 'content' => '<?php // calc'], ['id' => 'c2', 'content' => 'Awaiting user confirmation. Stop here — do not retry this action.']],
            ]], [['index' => 1, 'reference' => 'calc.php', 'name' => 'calc.php', 'host' => '']]));
        $approval = (new ToolApprovalRequest())->setConversation($conversation)->setToolName('fs_edit')->setToolLabel('Edit')->setArguments($approved ?? self::ARGUMENTS)->setStatus($status);

        foreach ([$conversation, $question, $waiting, $approval] as $entity) {
            $em->persist($entity);
            $em->flush();
        }

        return [$conversation, $user, $question, $waiting, $approval];
    }

    /**
     * @return list<\Symfony\AI\Platform\Message\MessageInterface> what the model was sent
     */
    private function runWith(Conversation $conversation, User $user, UserMessage $message, bool $realToolbox = false): array
    {
        $sent = [];
        $agent = new class($sent) implements AgentInterface {
            /** @param list<\Symfony\AI\Platform\Message\MessageInterface> $sent */
            public function __construct(private array &$sent)
            {
            }

            public function call(string|MessageBag|AiUserMessage $input, array $options = []): Execution
            {
                \assert($input instanceof MessageBag);
                // the system prompt is the pipeline's business, not this test's
                $this->sent = array_values(array_filter($input->getMessages(), static fn ($m): bool => $m instanceof AiUserMessage || $m instanceof AssistantMessage || $m instanceof ToolCallMessage));

                return new Execution(static function (): \Generator {
                    yield new Progress('delta', 'Received a streamed delta.', new TextDelta('Fixed.'));
                    yield new UpdateResult(new TextResult(''));
                }, true);
            }

            public function getName(): string
            {
                return 'recording';
            }
        };

        $this->executed = [];
        $toolbox = new class($this->executed) implements ToolboxInterface {
            /** @param list<array{string, string, array<string, mixed>}> $executed */
            public function __construct(private array &$executed)
            {
            }

            public function getTools(): array
            {
                return [];
            }

            public function execute(ToolCall $toolCall): ToolResult
            {
                $this->executed[] = [$toolCall->getId(), $toolCall->getName(), $toolCall->getArguments()];

                return new ToolResult($toolCall, 'edited '.($toolCall->getArguments()['path'] ?? '?'));
            }
        };

        if (!$realToolbox) {
            self::getContainer()->set(ApprovedCallRunner::class, new ApprovedCallRunner($toolbox));
        }
        self::getContainer()->set(AgentFactory::class, new StubAgentFactory($agent));
        self::getContainer()->get(ConversationRunner::class)->run($message, $user);

        return $sent;
    }

    /**
     * @return list<ChatMessage>
     */
    private function answersOf(Conversation $conversation): array
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->getRepository(ChatMessage::class)->findBy(['conversation' => $conversation->getId(), 'role' => 'assistant'], ['id' => 'ASC']);
    }
}
