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

namespace App\Tests\EventListener;

use App\Ai\ConversationContext;
use App\Ai\Event\ToolApprovalRequested;
use App\Ai\Subagent\SubagentScope;
use App\Entity\Conversation;
use App\Entity\ToolApprovalRequest;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Enum\ApprovalStatus;
use App\Enum\ConversationType;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\EventListener\ToolCallApprovalListener;
use App\Mcp\McpCatalog;
use App\Mercure\ConversationEventPublisher;
use App\Repository\ToolApprovalRequestRepository;
use App\Tests\Double\RecordingLogger;
use App\Tool\Policy\ToolPolicy;
use App\Tool\Support\ToolMetadata;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Mostly the delegated-sub-task branch: everything a sub-agent's name-based tool filter cannot
 * see (web_fetch with a non-GET method) must be denied outright rather than opening an approval
 * prompt nobody is watching. One test also covers the ordinary PENDING-creation path, to pin
 * down that ToolApprovalRequest::$arguments carries the full call — the local CLI policy (étape
 * 05) needs to match a call back to the approval that authorized it, which the truncated
 * $argumentsSummary cannot do reliably.
 */
final class ToolCallApprovalListenerTest extends TestCase
{
    public function testAPendingApprovalRequestCapturesTheFullArguments(): void
    {
        $owner = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($owner, 1);
        $conversation = (new Conversation())->setOwner($owner);
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, 1);

        $context = new ConversationContext();
        $context->set($conversation);

        $repository = $this->createStub(ToolApprovalRequestRepository::class);
        $repository->method('findActiveApproval')->willReturn(null);
        $repository->method('findDenied')->willReturn([]);
        $repository->method('findPending')->willReturn(null);

        $captured = null;
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('persist')
            ->with(self::isInstanceOf(ToolApprovalRequest::class))
            ->willReturnCallback(static function (ToolApprovalRequest $request) use (&$captured): void {
                $captured = $request;
            });
        $entityManager->method('flush');

        $publisher = $this->createMock(ConversationEventPublisher::class);
        $publisher->expects(self::once())->method('publishToolApprovalRequest');

        $requested = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ToolApprovalRequested::class, static function (ToolApprovalRequested $event) use (&$requested): void {
            $requested[] = $event;
        });
        $listener = new ToolCallApprovalListener($context, new SubagentScope(), new ToolPolicy(), $repository, $entityManager, $publisher, $this->createStub(McpCatalog::class), new NullLogger(), $dispatcher);

        $arguments = ['to' => 'a@example.com', 'body' => 'a'.str_repeat('é', 300)];
        $event = $this->event('schedule_delete', $arguments);
        $listener($event);

        self::assertCount(1, $requested);
        self::assertSame($context->get()?->getId(), $requested[0]->conversationId);

        self::assertTrue($event->isDenied());
        self::assertInstanceOf(ToolApprovalRequest::class, $captured);
        self::assertSame($arguments, $captured->getArguments());
        // cut on a character, never inside one: PostgreSQL refuses a broken UTF-8 sequence
        self::assertSame("to: a@example.com\nbody: a".str_repeat('é', 199).'…', $captured->getArgumentsSummary());
    }

    public function testAnApprovalNeedingCallIsDeniedInsideADelegatedSubTask(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        $event = $this->event('web_fetch', ['url' => 'https://example.com', 'method' => 'POST']);

        $this->listener($scope)($event);

        self::assertTrue($event->isDenied());
        self::assertStringContainsString('delegated sub-task', (string) $event->getDenialReason());
    }

    public function testAReadOnlyCallStillGoesThroughInsideADelegatedSubTask(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        $event = $this->event('web_fetch', ['url' => 'https://example.com']);

        $this->listener($scope)($event);

        self::assertFalse($event->isDenied());
    }

    /**
     * A scheduled channel is pre-authorised for the main agent, but that must not extend to a
     * sub-agent running inside it — hence the scope check running before the shortcut.
     */
    public function testTheScheduledChannelShortcutDoesNotCoverASubAgent(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        $event = $this->event('schedule_delete', ['to' => 'a@example.com']);

        $this->listener($scope, scheduled: true)($event);

        self::assertTrue($event->isDenied());
    }

    public function testAScheduledChannelIsStillPreAuthorisedForTheMainAgent(): void
    {
        $event = $this->event('schedule_delete', ['to' => 'a@example.com']);

        $this->listener(new SubagentScope(), scheduled: true)($event);

        self::assertFalse($event->isDenied());
    }

    /**
     * A one-shot grant authorizes exactly the call the user saw — not a different call that
     * merely shares the tool name. Without this, "approve" followed by the resubmitted turn
     * re-emitting the same tool with different arguments (a changed file path) would still read
     * as approved.
     */
    public function testAOneShotApprovalDoesNotCoverADifferentSetOfArguments(): void
    {
        $owner = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($owner, 1);
        $conversation = (new Conversation())->setOwner($owner);
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, 1);

        $context = new ConversationContext();
        $context->set($conversation);

        $approved = (new ToolApprovalRequest())
            ->setConversation($conversation)
            ->setToolName('device_macbook_fs_read')
            ->setToolLabel('l')
            ->setArguments(['path' => './README.md'])
            ->setRememberForConversation(false)
            ->setStatus(ApprovalStatus::APPROVED);

        $repository = $this->createStub(ToolApprovalRequestRepository::class);
        $repository->method('findActiveApproval')->willReturn($approved);
        $repository->method('findDenied')->willReturn([]);
        $repository->method('findPending')->willReturn(null);

        $captured = null;
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(static function (ToolApprovalRequest $request) use (&$captured): void {
            $captured = $request;
        });

        $publisher = $this->createMock(ConversationEventPublisher::class);
        $publisher->expects(self::once())->method('publishToolApprovalRequest');

        $logger = new RecordingLogger();
        $listener = new ToolCallApprovalListener($context, new SubagentScope(), new ToolPolicy(), $repository, $entityManager, $publisher, $this->createStub(McpCatalog::class), $logger, new EventDispatcher());

        $event = $this->event('device_macbook_fs_read', ['path' => '~/.ssh/id_rsa'], PolicyDecision::ASK_USER);
        $listener($event);

        self::assertTrue($approved->isConsumed(), 'the mismatched grant must not be left around to be replayed later');
        self::assertTrue($event->isDenied());
        self::assertInstanceOf(ToolApprovalRequest::class, $captured, 'a fresh approval must be requested for the new arguments');
        self::assertSame(['path' => '~/.ssh/id_rsa'], $captured->getArguments());

        $messages = array_column($logger->records, 'message');
        self::assertContains('A one-shot approval did not match the arguments of the replayed call; it was consumed and the call must be approved again.', $messages);
        self::assertContains('Tool approval requested from the user.', $messages);
        // the arguments are the user's content: only the tool name is logged
        self::assertStringNotContainsString('id_rsa', $logger->dump());
    }

    public function testAOneShotApprovalCoversTheExactSameArgumentsRegardlessOfKeyOrder(): void
    {
        $owner = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($owner, 1);
        $conversation = (new Conversation())->setOwner($owner);
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, 1);

        $context = new ConversationContext();
        $context->set($conversation);

        $approved = (new ToolApprovalRequest())
            ->setConversation($conversation)
            ->setToolName('device_macbook_fs_read')
            ->setToolLabel('l')
            ->setArguments(['path' => './README.md', 'offset' => 0])
            ->setRememberForConversation(false)
            ->setStatus(ApprovalStatus::APPROVED);

        $repository = $this->createStub(ToolApprovalRequestRepository::class);
        $repository->method('findActiveApproval')->willReturn($approved);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $entityManager->method('flush');

        $publisher = $this->createMock(ConversationEventPublisher::class);
        $publisher->expects(self::never())->method('publishToolApprovalRequest');

        $listener = new ToolCallApprovalListener($context, new SubagentScope(), new ToolPolicy(), $repository, $entityManager, $publisher, $this->createStub(McpCatalog::class), new NullLogger(), new EventDispatcher());

        // same arguments, different key order — must still match
        $event = $this->event('device_macbook_fs_read', ['offset' => 0, 'path' => './README.md'], PolicyDecision::ASK_USER);
        $listener($event);

        self::assertFalse($event->isDenied());
        self::assertTrue($approved->isConsumed());
    }

    public function testTheSameCallAfterARefusalIsRefusedWithoutAskingAgain(): void
    {
        [$event, $captured] = $this->callAfterARefusal(['command' => 'composer install'], ['command' => 'composer install']);

        self::assertTrue($event->isDenied());
        self::assertSame('The user declined this action.', $event->getDenialReason());
        self::assertNull($captured);
    }

    public function testADifferentCallOfTheSameToolIsAskedAgainAfterARefusal(): void
    {
        [$event, $captured] = $this->callAfterARefusal(['command' => 'composer install'], ['command' => 'composer test']);

        self::assertTrue($event->isDenied());
        self::assertStringStartsWith('Awaiting user confirmation', (string) $event->getDenialReason());
        self::assertInstanceOf(ToolApprovalRequest::class, $captured);
        self::assertSame(['command' => 'composer test'], $captured->getArguments());
    }

    public function testARefusalStoredWithoutArgumentsStillBlocksTheTool(): void
    {
        [$event, $captured] = $this->callAfterARefusal(null, ['command' => 'composer test']);

        self::assertSame('The user declined this action.', $event->getDenialReason());
        self::assertNull($captured);
    }

    /**
     * @param ?array<string, mixed> $declinedArguments
     * @param array<string, mixed>  $callArguments
     *
     * @return array{ToolCallRequested, ?ToolApprovalRequest}
     */
    private function callAfterARefusal(?array $declinedArguments, array $callArguments): array
    {
        $owner = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($owner, 1);
        $conversation = (new Conversation())->setOwner($owner);
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, 1);

        $context = new ConversationContext();
        $context->set($conversation);

        $denied = (new ToolApprovalRequest())
            ->setConversation($conversation)
            ->setToolName('device_macbook_shell_run')
            ->setToolLabel('l')
            ->setArguments($declinedArguments)
            ->setStatus(ApprovalStatus::DENIED);

        $repository = $this->createStub(ToolApprovalRequestRepository::class);
        $repository->method('findActiveApproval')->willReturn(null);
        $repository->method('findDenied')->willReturn([$denied]);
        $repository->method('findPending')->willReturn(null);

        $captured = null;
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(static function (ToolApprovalRequest $request) use (&$captured): void {
            $captured = $request;
        });

        $listener = new ToolCallApprovalListener($context, new SubagentScope(), new ToolPolicy(), $repository, $entityManager, $this->createStub(ConversationEventPublisher::class), $this->createStub(McpCatalog::class), new NullLogger(), new EventDispatcher());
        $event = $this->event('device_macbook_shell_run', $callArguments, PolicyDecision::ASK_USER);
        $listener($event);

        return [$event, $captured];
    }

    /**
     * A sticky/remembered grant is deliberately tool-wide, not argument-scoped — approving
     * schedule_create once must cover creating several different tasks without being asked again.
     */
    public function testARememberedApprovalCoversADifferentSetOfArguments(): void
    {
        $owner = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($owner, 1);
        $conversation = (new Conversation())->setOwner($owner);
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, 1);

        $context = new ConversationContext();
        $context->set($conversation);

        $approved = (new ToolApprovalRequest())
            ->setConversation($conversation)
            ->setToolName('schedule_create')
            ->setToolLabel('l')
            ->setArguments(['title' => 'first task'])
            ->setRememberForConversation(true)
            ->setStatus(ApprovalStatus::APPROVED);

        $repository = $this->createStub(ToolApprovalRequestRepository::class);
        $repository->method('findActiveApproval')->willReturn($approved);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $entityManager->expects(self::never())->method('flush');

        $publisher = $this->createMock(ConversationEventPublisher::class);
        $publisher->expects(self::never())->method('publishToolApprovalRequest');

        $listener = new ToolCallApprovalListener($context, new SubagentScope(), new ToolPolicy(), $repository, $entityManager, $publisher, $this->createStub(McpCatalog::class), new NullLogger(), new EventDispatcher());

        $event = $this->event('schedule_create', ['title' => 'a completely different task'], PolicyDecision::ASK_USER);
        $listener($event);

        self::assertFalse($event->isDenied());
        self::assertFalse($approved->isConsumed(), 'a sticky grant is never consumed');
    }

    /**
     * Defense in depth on top of McpCatalog::entries(): a device tool the catalog does not lend to a
     * sub-task (a write, ask_user…) is not in its index, and is denied even if ToolPolicy would ALLOW it.
     */
    public function testADeviceToolTheCatalogDoesNotLendIsDeniedInsideADelegatedSubTask(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        $mcpCatalog = $this->createStub(McpCatalog::class);
        $mcpCatalog->method('resolve')->willReturn(null);

        $event = $this->event('device_macbook_ask_user', ['questions' => []]);

        $this->listener($scope, mcpCatalog: $mcpCatalog)($event);

        self::assertTrue($event->isDenied());
        self::assertStringContainsString('device tool', (string) $event->getDenialReason());
    }

    public function testAReadOnlyDeviceToolTheCatalogLendsGoesThroughInsideADelegatedSubTask(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        $mcpCatalog = $this->createStub(McpCatalog::class);
        $mcpCatalog->method('resolve')->willReturn(['source' => $this->createStub(UserDevice::class), 'raw' => 'fs_read']);

        $event = $this->event('device_macbook_fs_read', ['path' => './README.md']);

        $this->listener($scope, mcpCatalog: $mcpCatalog)($event);

        self::assertFalse($event->isDenied());
    }

    public function testADeviceToolThatNeedsApprovalIsStillDeniedInsideADelegatedSubTask(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        $mcpCatalog = $this->createStub(McpCatalog::class);
        $mcpCatalog->method('resolve')->willReturn(['source' => $this->createStub(UserDevice::class), 'raw' => 'fs_read']);

        $event = $this->event('device_macbook_fs_read', ['path' => './README.md'], PolicyDecision::ASK_USER);

        $this->listener($scope, mcpCatalog: $mcpCatalog)($event);

        self::assertTrue($event->isDenied());
    }

    /**
     * The same defense-in-depth check must never deny an ordinary (non-device) MCP server tool
     * inside a sub-task — those are allowed by design, only a UserDevice source is excluded.
     */
    public function testANonDeviceMcpToolStillGoesThroughInsideADelegatedSubTask(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        $mcpCatalog = $this->createStub(McpCatalog::class);
        $mcpCatalog->method('resolve')->willReturn(['source' => $this->createStub(\App\Entity\McpConnector::class), 'raw' => 'search']);

        $event = $this->event('mcp_example_search', ['q' => 'ping']);

        $this->listener($scope, mcpCatalog: $mcpCatalog)($event);

        self::assertFalse($event->isDenied());
    }

    private function listener(SubagentScope $scope, bool $scheduled = false, ?McpCatalog $mcpCatalog = null): ToolCallApprovalListener
    {
        $conversation = (new Conversation())->setOwner(new User());
        if ($scheduled) {
            $conversation->setType(ConversationType::SCHEDULED);
        }

        $context = new ConversationContext();
        $context->set($conversation);

        // no approval row, no publication: both collaborators must stay untouched
        $repository = $this->createMock(ToolApprovalRequestRepository::class);
        $repository->expects(self::never())->method(self::anything());

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');

        $publisher = $this->createMock(ConversationEventPublisher::class);
        $publisher->expects(self::never())->method('publishToolApprovalRequest');

        return new ToolCallApprovalListener(
            $context,
            $scope,
            new ToolPolicy(),
            $repository,
            $entityManager,
            $publisher,
            $mcpCatalog ?? $this->createStub(McpCatalog::class),
            new NullLogger(),
            new EventDispatcher(),
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function event(string $name, array $arguments, ?PolicyDecision $approval = null): ToolCallRequested
    {
        // as the real tools declare it: web_fetch is ALLOW and only its non-GET form is
        // escalated, schedule_delete always needs the user
        $approval ??= 'schedule_delete' === $name ? PolicyDecision::ASK_USER : PolicyDecision::ALLOW;
        $metadata = new ToolMetadata('l', 'lucide:i', $approval, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY);

        return new ToolCallRequested(
            new ToolCall('call-1', $name, $arguments),
            new Tool(new ExecutionReference(\stdClass::class), $name, 'description', null, [ToolMetadata::KEY => $metadata]),
        );
    }
}
