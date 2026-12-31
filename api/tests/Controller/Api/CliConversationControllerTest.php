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

use App\Dto\CliStartRequest;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\DeviceSession;
use App\Entity\MessageAttachment;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Enum\ConversationSurface;
use App\Factory\UserFactory;
use App\Health\HeartbeatRepository;
use App\Message\UserMessage;
use App\Tests\Attachment\AttachmentFixture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class CliConversationControllerTest extends WebTestCase
{
    public function testStartLinksTheConversationToTheCurrentDevice(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);

        $client->request('POST', '/api/cli/conversations', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['message' => 'hello from the CLI', 'prompt' => 'You are a terminal agent.', 'context' => 'Use make test.'], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(201);
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['uuid', 'id', 'privacy', 'mercure', 'awaiting_reply', 'model', 'reasoning'], array_keys($data));
        self::assertNotNull($data['model']);
        self::assertSame(['jwt', 'topics'], array_keys($data['mercure']));

        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $conversation = $em->getRepository(Conversation::class)->find($data['id']);
        \assert($conversation instanceof Conversation);
        self::assertSame($device->getId(), $conversation->getDevice()?->getId());
        self::assertSame(ConversationSurface::CLI, $conversation->getSurface());
        self::assertSame('You are a terminal agent.', $conversation->getAgentPrompt());
        self::assertSame('Use make test.', $conversation->getAgentContext());
    }

    public function testATierThatReadsACompactPromptGetsTheShortVariantTheCliSent(): void
    {
        $client = self::createClient();
        [$token] = $this->createDevice(UserFactory::createOne());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);

        $prompts = [];
        foreach (['private', 'fast'] as $tier) {
            $client->request('POST', '/api/cli/conversations', server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'CONTENT_TYPE' => 'application/json',
            ], content: json_encode(['message' => 'hello', 'prompt' => 'The long one.', 'prompt_compact' => 'The short one.', 'tier' => $tier], \JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(201);

            $id = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['id'];
            $prompts[$tier] = $em->getRepository(Conversation::class)->find($id)?->getAgentPrompt();
        }

        self::assertSame(['private' => 'The short one.', 'fast' => 'The long one.'], $prompts);
    }

    public function testStartRejectsAnOverlongContext(): void
    {
        $client = self::createClient();
        [$token] = $this->createDevice(UserFactory::createOne());

        $client->request('POST', '/api/cli/conversations', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['message' => 'hello', 'prompt' => 'p', 'context' => str_repeat('x', CliStartRequest::MAX_CONTEXT_LENGTH + 1)], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(422);
    }

    public function testStartRejectsAnOverlongMessage(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token] = $this->createDevice($user);

        $client->request('POST', '/api/cli/conversations', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['message' => str_repeat('x', 100_001), 'prompt' => 'You are a terminal agent.'], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(422);
    }

    public function testStartRejectsAnOverlongReasoningMode(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token] = $this->createDevice($user);

        $client->request('POST', '/api/cli/conversations', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['message' => 'hello', 'reasoning' => str_repeat('x', 256), 'prompt' => 'You are a terminal agent.'], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(422);
    }

    public function testStartRateLimitsByDevice(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token] = $this->createDevice($user);

        // config/packages/rate_limiter.yaml: device_message = 30 / minute per device.
        for ($i = 0; $i < 30; ++$i) {
            $client->request('POST', '/api/cli/conversations', server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'CONTENT_TYPE' => 'application/json',
            ], content: json_encode(['message' => 'hello #'.$i, 'prompt' => 'You are a terminal agent.'], \JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(201);
        }

        $client->request('POST', '/api/cli/conversations', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['message' => 'one too many', 'prompt' => 'You are a terminal agent.'], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(429);
    }

    public function testStartRequiresThePromptTheCliOwns(): void
    {
        $client = self::createClient();
        [$token] = $this->createDevice(UserFactory::createOne());

        foreach ([['message' => 'hi'], ['message' => 'hi', 'prompt' => '  ']] as $body) {
            $client->request('POST', '/api/cli/conversations', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'], content: json_encode($body, \JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(422, json_encode($body));
        }
    }

    public function testAppendMessageIsRejectedForAConversationLinkedToAnotherDevice(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [, $ownerDevice] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $ownerDevice);

        [$otherToken] = $this->createDevice($user);

        $client->request('POST', \sprintf('/api/cli/conversations/%s/messages', $conversation->getUuid()), server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$otherToken,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['message' => 'should not go through'], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(403);
    }

    public function testAppendMessageSucceedsForTheOwningDevice(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);

        $client->request('POST', \sprintf('/api/cli/conversations/%s/messages', $conversation->getUuid()), server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['message' => 'a follow-up'], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(202);
    }

    public function testStartAcceptsFilesAsMultipartAndKeepsThemOnTheMessage(): void
    {
        $client = self::createClient();
        [$token, $device] = $this->createDevice(UserFactory::createOne());

        $data = $this->sendMultipart($client, '/api/cli/conversations', $token, ['message' => 'see the chart', 'prompt' => 'p', 'tier' => 'medium'], [
            AttachmentFixture::upload('chart.png', AttachmentFixture::png()),
            AttachmentFixture::upload('notes.csv', "a,b\n1,2"),
        ]);

        self::assertResponseStatusCodeSame(201);
        $conversation = $this->find($data['id']);
        self::assertSame($device->getId(), $conversation->getDevice()?->getId());
        $stored = $this->em()->getRepository(MessageAttachment::class)->findBy([], ['id' => 'ASC']);
        self::assertSame(['chart.png', 'notes.csv'], array_map(static fn (MessageAttachment $a): string => $a->getFilename(), $stored));
        self::assertCount(1, $this->queuedTurns());
    }

    public function testStartAcceptsAMessageMadeOfFilesOnly(): void
    {
        $client = self::createClient();
        [$token] = $this->createDevice(UserFactory::createOne());

        $this->sendMultipart($client, '/api/cli/conversations', $token, ['prompt' => 'p'], [AttachmentFixture::upload('notes.csv', "a,b\n1,2")]);

        self::assertResponseStatusCodeSame(201);
    }

    public function testStartRefusesABlankMessageWithoutFiles(): void
    {
        $client = self::createClient();
        [$token] = $this->createDevice(UserFactory::createOne());

        $data = $this->sendMultipart($client, '/api/cli/conversations', $token, ['message' => '  ', 'prompt' => 'p'], []);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('message', $data['violations'][0]['propertyPath']);
    }

    public function testStartRefusesAnImageOnATierWithoutVision(): void
    {
        $client = self::createClient();
        [$token] = $this->createDevice(UserFactory::createOne());

        $data = $this->sendMultipart($client, '/api/cli/conversations', $token, ['message' => 'look', 'prompt' => 'p', 'tier' => 'fast'], [AttachmentFixture::upload('chart.png', AttachmentFixture::png())]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('attachments', $data['violations'][0]['propertyPath']);
        self::assertSame(0, $this->em()->getRepository(Conversation::class)->count([]));
        self::assertCount(0, $this->queuedTurns());
    }

    public function testOneBadFileRefusesTheWholeBatch(): void
    {
        $client = self::createClient();
        [$token] = $this->createDevice(UserFactory::createOne());

        $this->sendMultipart($client, '/api/cli/conversations', $token, ['message' => 'two files', 'prompt' => 'p'], [
            AttachmentFixture::upload('ok.txt', 'fine'),
            AttachmentFixture::upload('tool.zip', "PK\x03\x04\0\0"),
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->em()->getRepository(Conversation::class)->count([]));
        self::assertSame(0, $this->em()->getRepository(MessageAttachment::class)->count([]));
    }

    public function testAppendAcceptsAFileForTheOwningDevice(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);

        $this->sendMultipart($client, \sprintf('/api/cli/conversations/%s/messages', $conversation->getUuid()), $token, ['message' => 'and this one'], [AttachmentFixture::upload('data.csv', "a,b\n1,2")]);

        self::assertResponseStatusCodeSame(202);
        $stored = $this->em()->getRepository(MessageAttachment::class)->findAll();
        self::assertCount(1, $stored);
        self::assertSame('data.csv', $stored[0]->getFilename());
    }

    public function testAppendRefusesFilesOnAnotherDevicesConversation(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [, $device] = $this->createDevice($user);
        [$otherToken] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);

        $this->sendMultipart($client, \sprintf('/api/cli/conversations/%s/messages', $conversation->getUuid()), $otherToken, ['message' => 'nope'], [AttachmentFixture::upload('data.csv', 'a')]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->em()->getRepository(MessageAttachment::class)->count([]));
    }

    public function testAppendRefusesAnImageOnATierWithoutVision(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);

        $data = $this->sendMultipart($client, \sprintf('/api/cli/conversations/%s/messages', $conversation->getUuid()), $token, ['message' => 'look', 'tier' => 'fast'], [AttachmentFixture::upload('chart.png', AttachmentFixture::png())]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('attachments', $data['violations'][0]['propertyPath']);
    }

    public function testMeAdvertisesTheUploadLimits(): void
    {
        $client = self::createClient();
        [$token] = $this->createDevice(UserFactory::createOne());

        $client->request('GET', '/api/cli/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['max_file_bytes', 'max_files', 'max_total_bytes'], array_keys($data['server']['uploads']));
        self::assertGreaterThan(0, $data['server']['uploads']['max_files']);
    }

    public function testStartBindsTheConversationToTheSessionAndHearsOnItsTopicOnly(): void
    {
        $client = self::createClient();
        [$token, $device] = $this->createDevice(UserFactory::createOne());
        $session = $this->sessionFor($device);

        $client->request('POST', '/api/cli/conversations', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_X_ADA_SESSION' => (string) $session->getPublicId(),
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['message' => 'hi', 'prompt' => 'p'], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(201);
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($session->getId(), $this->find($data['id'])->getDeviceSession()?->getId());
        self::assertCount(2, $data['mercure']['topics']);
        self::assertStringEndsWith('/session/'.$session->getPublicId(), $data['mercure']['topics'][0]);
    }

    public function testStartWithAnUnknownSessionAsksToAnnounceAgain(): void
    {
        $client = self::createClient();
        [$token] = $this->createDevice(UserFactory::createOne());

        $client->request('POST', '/api/cli/conversations', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_X_ADA_SESSION' => '0198f2e4-0000-7000-8000-0000000000ff',
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['message' => 'hi', 'prompt' => 'p'], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(409);
    }

    public function testAppendTakesTheBindingAndAnOlderCliWithoutSessionReleasesIt(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);
        $first = $this->sessionFor($device);
        $second = $this->sessionFor($device);
        $append = static fn (?DeviceSession $session) => $client->request('POST', \sprintf('/api/cli/conversations/%s/messages', $conversation->getUuid()), server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ] + (null === $session ? [] : ['HTTP_X_ADA_SESSION' => (string) $session->getPublicId()]), content: json_encode(['message' => 'go'], \JSON_THROW_ON_ERROR));

        $append($first);
        self::assertResponseStatusCodeSame(202);
        self::assertSame($first->getId(), $this->find($conversation->getId())->getDeviceSession()?->getId());

        $append($second);
        self::assertSame($second->getId(), $this->find($conversation->getId())->getDeviceSession()?->getId());

        $append(null);
        self::assertNull($this->find($conversation->getId())->getDeviceSession());
    }

    public function testShowSaysWhenAnotherLiveTerminalHoldsTheTools(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);
        $mine = $this->sessionFor($device);
        $other = $this->sessionFor($device);
        $conversation->setDeviceSession($other);
        $this->flush();
        $show = static function (DeviceSession $viewer) use ($client, $conversation, $token): bool {
            $client->request('GET', \sprintf('/api/cli/conversations/%s', $conversation->getUuid()), server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'HTTP_X_ADA_SESSION' => (string) $viewer->getPublicId(),
            ]);
            self::assertResponseIsSuccessful();

            return json_decode((string) $client->getResponse()->getContent(), true)['open_elsewhere'];
        };

        self::assertTrue($show($mine));
        self::assertFalse($show($other), 'the holder itself is not "elsewhere"');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->getConnection()->executeStatement('UPDATE device_session SET last_seen_at = :old WHERE id = :id', ['old' => '2000-01-01 00:00:00', 'id' => $other->getId()]);
        self::assertFalse($show($mine), 'a dead holder frees the conversation');
        self::assertSame($other->getId(), $this->find($conversation->getId())->getDeviceSession()?->getId(), 'a GET never rebinds');
    }

    public function testShowReturnsTheHistoryAndAMercureToken(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);

        $client->request('GET', \sprintf('/api/cli/conversations/%s', $conversation->getUuid()), server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ]);

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['uuid', 'id', 'title', 'model', 'reasoning', 'privacy', 'messages', 'pending_approvals', 'awaiting_reply', 'mercure', 'context_tokens', 'open_elsewhere', 'workspace', 'web_visible'], array_keys($data));
        self::assertSame((string) $conversation->getUuid(), $data['uuid']);
        self::assertNull($data['context_tokens']);
        self::assertSame(['jwt', 'topics'], array_keys($data['mercure']));
        self::assertIsArray($data['messages']);
        self::assertIsArray($data['pending_approvals']);
    }

    public function testListReturnsOnlyThisDevicesConversationsNewestFirst(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $deviceA] = $this->createDevice($user);
        [, $deviceB] = $this->createDevice($user);
        $older = $this->conversationFor($user, $deviceA);
        $newer = $this->conversationFor($user, $deviceA);
        $this->conversationFor($user, $deviceB);

        $older->markActivity(new \DateTimeImmutable('-2 hours'));
        $newer->markActivity(new \DateTimeImmutable('-1 hour'));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->flush();

        $client->request('GET', '/api/cli/conversations', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['conversations'], array_keys($data));
        self::assertSame([(string) $newer->getUuid(), (string) $older->getUuid()], array_column($data['conversations'], 'uuid'));
        self::assertSame(['uuid', 'id', 'title', 'title_pending', 'model', 'last_activity_at', 'created_at', 'workspace', 'web_visible'], array_keys($data['conversations'][0]));
    }

    public function testListKeepsToOneFolderWhenAsked(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        // one older than the field belongs to no folder
        $this->conversationFor($user, $device);
        $here = hash('sha256', '/work/here');
        $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'];

        $client->request('POST', '/api/cli/conversations', server: $server, content: json_encode(['message' => 'in this folder', 'prompt' => 'p', 'workspace' => $here], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $started = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['uuid'];
        $client->request('POST', '/api/cli/conversations', server: $server, content: json_encode(['message' => 'elsewhere', 'prompt' => 'p', 'workspace' => hash('sha256', '/work/there')], \JSON_THROW_ON_ERROR));

        $client->request('GET', '/api/cli/conversations?workspace='.$here, server: $server);
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([[$started, $here]], array_map(static fn (array $c): array => [$c['uuid'], $c['workspace']], $data['conversations']));

        $client->request('GET', '/api/cli/conversations', server: $server);
        self::assertCount(3, json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['conversations']);

        $client->request('GET', '/api/cli/conversations/'.$started, server: $server);
        self::assertSame($here, json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['workspace']);
    }

    public function testATerminalTurnGoesToItsOwnQueueOnlyWhileItsWorkerIsAlive(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        [$token] = $this->createDevice(UserFactory::createOne());
        $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'];
        $queued = static fn (string $transport): int => \count(self::getContainer()->get('messenger.transport.'.$transport)->getSent());

        $client->request('POST', '/api/cli/conversations', server: $server, content: json_encode(['message' => 'no worker yet', 'prompt' => 'p'], \JSON_THROW_ON_ERROR));
        self::assertSame([1, 0], [$queued('chat'), $queued('chat_cli')]);

        self::getContainer()->get(HeartbeatRepository::class)->beat('worker:host-b:chat_cli', new \DateTimeImmutable());
        $client->request('POST', '/api/cli/conversations', server: $server, content: json_encode(['message' => 'the worker is there', 'prompt' => 'p'], \JSON_THROW_ON_ERROR));
        // the transports of the test are emptied at each request
        self::assertSame([0, 1], [$queued('chat'), $queued('chat_cli')]);
    }

    public function testStartRefusesAFolderThatIsNotAHash(): void
    {
        $client = self::createClient();
        [$token] = $this->createDevice(UserFactory::createOne());

        $client->request('POST', '/api/cli/conversations', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'], content: json_encode(['message' => 'hi', 'prompt' => 'p', 'workspace' => '/Users/jane/project'], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(422);
    }

    public function testListCapsTheLimit(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $this->conversationFor($user, $device);
        $this->conversationFor($user, $device);

        $client->request('GET', '/api/cli/conversations?limit=500', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertCount(2, $data['conversations']);

        $client->request('GET', '/api/cli/conversations?limit=1', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertCount(1, $data['conversations']);
    }

    public function testListRequiresAToken(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/cli/conversations');

        self::assertResponseStatusCodeSame(401);
    }

    public function testShowReportsTheContextSizeOfTheLastTurn(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $conversation->setContextTokens(14_200);
        $em->flush();

        $client->request('GET', \sprintf('/api/cli/conversations/%s', $conversation->getUuid()), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(14_200, $data['context_tokens']);
    }

    public function testShowReportsWhetherAReplyIsAwaited(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);

        foreach (['user' => true, 'assistant' => false] as $role => $awaiting) {
            $em->persist((new ChatMessage())->setConversation($conversation)->setRole($role)->setContent('x'));
            $em->flush();

            $client->request('GET', \sprintf('/api/cli/conversations/%s', $conversation->getUuid()), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
            $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame($awaiting, $data['awaiting_reply']);
        }
    }

    public function testCompactHasNothingToFoldInAShortConversation(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->persist((new ChatMessage())->setConversation($conversation)->setRole('user')->setContent('hi'));
        $em->persist((new ChatMessage())->setConversation($conversation)->setRole('assistant')->setContent('hello'));
        $em->flush();

        $client->request('POST', \sprintf('/api/cli/conversations/%s/compact', $conversation->getUuid()), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseIsSuccessful();
        self::assertSame(['folded' => 0], json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testCompactIsRefusedWhileATurnIsRunning(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->persist((new ChatMessage())->setConversation($conversation)->setRole('user')->setContent('hi'));
        $em->flush();

        $client->request('POST', \sprintf('/api/cli/conversations/%s/compact', $conversation->getUuid()), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('turn_in_progress', json_decode((string) $client->getResponse()->getContent(), true)['code']);
    }

    public function testCompactIsRefusedForAConversationLinkedToAnotherDevice(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [, $ownerDevice] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $ownerDevice);
        [$otherToken] = $this->createDevice($user);

        $client->request('POST', \sprintf('/api/cli/conversations/%s/compact', $conversation->getUuid()), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$otherToken]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testStopRequestsCancellationForTheOwningDevice(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device);

        $client->request('POST', \sprintf('/api/cli/conversations/%s/stop', $conversation->getUuid()), server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ]);

        self::assertResponseStatusCodeSame(204);
    }

    public function testAConversationReachesTheWebAppOnlyWhileItsTerminalSharesIt(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $device)->setSurface(ConversationSurface::CLI);
        $this->flush();
        $uri = \sprintf('/api/cli/conversations/%s', $conversation->getUuid());
        $terminal = ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'];
        $json = static fn (): array => json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $webStatus = static function () use ($client, $user, $conversation): int {
            $client->loginUser($user);
            $client->request('GET', '/api/web/conversations/'.$conversation->getUuid());

            return $client->getResponse()->getStatusCode();
        };

        $client->request('GET', $uri, server: $terminal);
        self::assertFalse($json()['web_visible']);
        self::assertSame(404, $webStatus());

        $client->request('POST', $uri.'/web-visibility', server: $terminal, content: '{"visible":true}');
        self::assertResponseIsSuccessful();
        self::assertSame(['web_visible' => true], $json());
        self::assertSame(200, $webStatus());
        $client->request('GET', '/api/cli/conversations', server: $terminal);
        self::assertTrue($json()['conversations'][0]['web_visible']);

        $client->request('POST', $uri.'/web-visibility', server: $terminal, content: '{"visible":false}');
        self::assertSame(['web_visible' => false], $json());
        self::assertSame(404, $webStatus());
    }

    public function testAnotherDeviceCannotShareAConversation(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [, $ownerDevice] = $this->createDevice($user);
        $conversation = $this->conversationFor($user, $ownerDevice)->setSurface(ConversationSurface::CLI);
        $this->flush();
        [$otherToken] = $this->createDevice($user);

        $client->request('POST', \sprintf('/api/cli/conversations/%s/web-visibility', $conversation->getUuid()), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$otherToken, 'CONTENT_TYPE' => 'application/json'], content: '{"visible":true}');

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->find((int) $conversation->getId())->isWebVisible());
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

    /**
     * What the CLI sends when a message carries files: a multipart form with `attachments[]`.
     *
     * @param array<string, string> $fields
     * @param list<UploadedFile>    $files
     *
     * @return array<string, mixed>
     */
    private function sendMultipart(KernelBrowser $client, string $uri, string $token, array $fields, array $files): array
    {
        $client->request('POST', $uri, $fields, ['attachments' => $files], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_ACCEPT' => 'application/json',
        ]);

        return json_decode((string) $client->getResponse()->getContent() ?: '{}', true) ?? [];
    }

    /**
     * @return list<UserMessage>
     */
    private function queuedTurns(): array
    {
        return array_values(array_map(
            static fn ($envelope): object => $envelope->getMessage(),
            array_filter(self::getQueuedMessages('chat'), static fn ($envelope): bool => $envelope->getMessage() instanceof UserMessage),
        ));
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);

        return $em;
    }

    private function sessionFor(UserDevice $device): DeviceSession
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $session = new DeviceSession($device, \Symfony\Component\Uid\Uuid::v7());
        $em->persist($session);
        $em->flush();

        return $session;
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

    private function find(int $id): Conversation
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->clear();
        $conversation = $em->getRepository(Conversation::class)->find($id);
        \assert($conversation instanceof Conversation);

        return $conversation;
    }

    private function flush(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->flush();
    }
}
