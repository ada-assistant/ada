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

namespace App\Tests\Controller\Api;

use App\Ai\Event\ToolApprovalResolved;
use App\Ai\ToolApprovalResolver;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\DeviceSession;
use App\Entity\ToolApprovalRequest;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Enum\ApprovalStatus;
use App\Factory\UserFactory;
use App\Message\UserMessage;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The API path for approving/denying a tool call — must produce exactly the same outcome as
 * App\Twig\Components\Chat::approveTool()/denyTool(), since both delegate to the same
 * App\Ai\ToolApprovalResolver.
 */
#[ResetDatabase]
final class CliApprovalControllerTest extends WebTestCase
{
    public function testApproveMarksTheRequestApproved(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);
        $request = $this->approvalRequestFor($conversation);

        $client->request('POST', \sprintf('/api/cli/conversations/%s/approvals/%d', $conversation->getUuid(), $request->getId()), server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['decision' => 'approve', 'remember' => true], \JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->refresh($request);
        self::assertSame(ApprovalStatus::APPROVED, $request->getStatus());
        self::assertTrue($request->isRememberForConversation());
    }

    #[TestWith(['approve', true])]
    #[TestWith(['deny', false])]
    public function testADecisionIsAnnouncedToWhoeverElseShowsTheQuestion(string $decision, bool $approved): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);
        $request = $this->approvalRequestFor($conversation);
        $resolved = [];
        $dispatcher = self::getContainer()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(ToolApprovalResolved::class, static function (ToolApprovalResolved $event) use (&$resolved): void {
            $resolved[] = $event;
        });

        $this->decide($client, $token, $conversation, $request, ['decision' => $decision]);

        self::assertResponseIsSuccessful();
        self::assertEquals([new ToolApprovalResolved((int) $request->getId(), (int) $conversation->getId(), $approved)], $resolved);
    }

    public function testTheDecidingTerminalTakesTheConversationsTools(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);
        $request = $this->approvalRequestFor($conversation);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $session = new DeviceSession($device, \Symfony\Component\Uid\Uuid::v7());
        $em->persist($session);
        $em->flush();

        $client->request('POST', \sprintf('/api/cli/conversations/%s/approvals/%d', $conversation->getUuid(), $request->getId()), server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_X_ADA_SESSION' => (string) $session->getPublicId(),
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['decision' => 'approve'], \JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
        $em->clear();
        self::assertSame($session->getId(), $em->getRepository(Conversation::class)->find($conversation->getId())?->getDeviceSession()?->getId());
    }

    public function testDenyMarksTheRequestDenied(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);
        $request = $this->approvalRequestFor($conversation);

        $client->request('POST', \sprintf('/api/cli/conversations/%s/approvals/%d', $conversation->getUuid(), $request->getId()), server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['decision' => 'deny'], \JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->refresh($request);
        self::assertSame(ApprovalStatus::DENIED, $request->getStatus());
    }

    public function testDenyWithResubmitReRunsTheLastUserMessage(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);
        $this->userMessageFor($conversation, 'run the tests');
        $request = $this->approvalRequestFor($conversation);

        $this->decide($client, $token, $conversation, $request, ['decision' => 'deny', 'resubmit' => true]);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->queuedTurns(), 'the turn runs again so the model reads the refusal');
    }

    public function testADenyWithoutResubmitLeavesTheTurnOver(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);
        $this->userMessageFor($conversation, 'run the tests');
        $request = $this->approvalRequestFor($conversation);

        $this->decide($client, $token, $conversation, $request, ['decision' => 'deny']);

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->queuedTurns());
    }

    public function testADecisionThatLostTheRaceResumesNothing(): void
    {
        self::createClient();
        $user = UserFactory::createOne();
        [, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);
        $this->userMessageFor($conversation, 'run the tests');
        $request = $this->approvalRequestFor($conversation);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $resolver = self::getContainer()->get(ToolApprovalResolver::class);
        \assert($resolver instanceof ToolApprovalResolver);

        // another request decided between this one's check and its act: the entity in memory still says pending
        $em->getConnection()->executeStatement('UPDATE tool_approval_request SET status = ? WHERE id = ?', [ApprovalStatus::DENIED->value, $request->getId()]);

        self::assertFalse($resolver->approve($request, true, $user->getId()));
        self::assertSame(ApprovalStatus::DENIED, $request->getStatus());
        self::assertCount(0, $this->queuedTurns());
    }

    public function testAnAlreadyResolvedRequestCannotBeDecidedAgain(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);
        $request = $this->approvalRequestFor($conversation);
        $request->setStatus(ApprovalStatus::DENIED);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->flush();

        $client->request('POST', \sprintf('/api/cli/conversations/%s/approvals/%d', $conversation->getUuid(), $request->getId()), server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['decision' => 'approve', 'remember' => true], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('already_resolved', (string) $client->getResponse()->getContent());
        $em->refresh($request);
        self::assertSame(ApprovalStatus::DENIED, $request->getStatus());
        self::assertFalse($request->isRememberForConversation());
    }

    public function testDecidingFromAnotherDeviceIsForbidden(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [, $ownerDevice] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $ownerDevice);
        $request = $this->approvalRequestFor($conversation);

        [$otherToken] = $this->createDevice($user);

        $client->request('POST', \sprintf('/api/cli/conversations/%s/approvals/%d', $conversation->getUuid(), $request->getId()), server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$otherToken,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['decision' => 'approve'], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function decide(KernelBrowser $client, string $token, Conversation $conversation, ToolApprovalRequest $request, array $payload): void
    {
        $client->request('POST', \sprintf('/api/cli/conversations/%s/approvals/%d', $conversation->getUuid(), $request->getId()), server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode($payload, \JSON_THROW_ON_ERROR));
    }

    private function userMessageFor(Conversation $conversation, string $content): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->persist((new ChatMessage())->setConversation($conversation)->setRole('user')->setContent($content));
        $em->flush();
    }

    /**
     * @return list<object>
     */
    private function queuedTurns(): array
    {
        return array_values(array_filter(self::getQueuedMessages('chat'), static fn ($envelope): bool => $envelope->getMessage() instanceof UserMessage));
    }

    /**
     * @return array{0: string, 1: UserDevice}
     */
    private function createDevice(User $user): array
    {
        $token = 'ada_test-token-'.bin2hex(random_bytes(8));

        $device = (new UserDevice())
            ->setUser($user)
            ->setName('Test device')
            ->setSlug('test-device-'.bin2hex(random_bytes(4)))
            ->setPlatform('darwin-arm64')
            ->setTokenHash(hash('sha256', $token));

        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->persist($device);
        $em->flush();

        return [$token, $device];
    }

    private function conversationFor(User $user, UserDevice $device): Conversation
    {
        $conversation = (new Conversation())->setOwner($user)->setDevice($device);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->persist($conversation);
        $em->flush();

        return $conversation;
    }

    private function approvalRequestFor(Conversation $conversation): ToolApprovalRequest
    {
        $request = (new ToolApprovalRequest())
            ->setConversation($conversation)
            ->setToolName('device_macbook_read')
            ->setToolLabel('tool.activity.default')
            ->setArguments(['path' => '/etc/hosts'])
            ->setStatus(ApprovalStatus::PENDING);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->persist($request);
        $em->flush();

        return $request;
    }
}
