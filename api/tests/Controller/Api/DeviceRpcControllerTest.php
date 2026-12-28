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

use App\Entity\DeviceRpcCall;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Factory\UserFactory;
use App\Repository\DeviceRpcCallRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class DeviceRpcControllerTest extends WebTestCase
{
    public function testAValidResponseIsStored(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $call = $this->createPendingCall($device, 'req-1');

        $client->request('POST', '/api/cli/rpc', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['jsonrpc' => '2.0', 'id' => 'req-1', 'result' => ['ok' => true]], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(204);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->refresh($call);
        self::assertTrue($call->isAnswered());
        self::assertSame(['jsonrpc' => '2.0', 'id' => 'req-1', 'result' => ['ok' => true]], $call->getResponse());
    }

    public function testAnAnswerMarksTheDeviceAlive(): void
    {
        $client = self::createClient();
        [$token, $device] = $this->createDevice(UserFactory::createOne());
        $this->createPendingCall($device, 'req-1');
        // a command that ran for minutes: nothing was heard from the device meanwhile
        $device->setLastSeenAt(new \DateTimeImmutable('-10 minutes'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $client->request('POST', '/api/cli/rpc', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['jsonrpc' => '2.0', 'id' => 'req-1', 'result' => ['ok' => true]], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(204);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->refresh($device);
        self::assertTrue($device->isAvailable(new \DateTimeImmutable(), 45));
    }

    public function testATerminalIsGivenTheCallsStillWaitingForIt(): void
    {
        $client = self::createClient();
        [$token, $device] = $this->createDevice(UserFactory::createOne());
        [, $other] = $this->createDevice(UserFactory::createOne());
        $this->createPendingCall($device, 'waiting');
        $this->createPendingCall($device, 'answered', answered: true);
        $this->createPendingCall($other, 'someone-elses');
        // its worker died: nobody would read the answer
        $this->createPendingCall($device, 'orphan');
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE device_rpc_call SET waited_at = :then WHERE request_id = :id', ['then' => (new \DateTimeImmutable('-5 minutes'))->format('Y-m-d H:i:s'), 'id' => 'orphan']);

        $client->request('GET', '/api/cli/rpc/pending', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['waiting'], array_column($data['calls'], 'id'));
    }

    public function testACallAddressedToAnotherTerminalOfTheDeviceIsNotHandedOut(): void
    {
        $client = self::createClient();
        [$token, $device] = $this->createDevice(UserFactory::createOne());
        $call = (new DeviceRpcCall())->setDevice($device)->setRequestId('elsewhere')->setRequest(['jsonrpc' => '2.0', 'id' => 'elsewhere', 'method' => 'tools/call', 'params' => ['_meta' => ['ada/session' => '0199a8b0-0000-7000-8000-00000000000a']]]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($call);
        $em->flush();

        $client->request('GET', '/api/cli/rpc/pending', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertSame([], json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['calls']);
    }

    public function testAWaitingWorkerKeepsItsCallAlive(): void
    {
        self::createClient();
        [, $device] = $this->createDevice(UserFactory::createOne());
        $this->createPendingCall($device, 'long');
        $repository = self::getContainer()->get(DeviceRpcCallRepository::class);
        $later = new \DateTimeImmutable('+10 minutes');

        self::assertSame([], $repository->findUnanswered($device, $later));

        $repository->stillWaiting((int) $device->getId(), 'long', $later);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertCount(1, $repository->findUnanswered($device, $later));
    }

    public function testAnUnknownRequestIdIs404(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token] = $this->createDevice($user);

        $client->request('POST', '/api/cli/rpc', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['jsonrpc' => '2.0', 'id' => 'does-not-exist', 'result' => []], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(404);
        self::assertSame('unknown_request', json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['code']);
    }

    public function testAnAlreadyAnsweredRequestIs409(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $this->createPendingCall($device, 'req-2', answered: true);

        $client->request('POST', '/api/cli/rpc', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['jsonrpc' => '2.0', 'id' => 'req-2', 'result' => []], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(409);
        self::assertSame('already_answered', json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['code']);
    }

    public function testARequestBelongingToAnotherDeviceIs404(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [, $otherDevice] = $this->createDevice($user);
        $this->createPendingCall($otherDevice, 'req-3');

        [$token] = $this->createDevice($user);

        $client->request('POST', '/api/cli/rpc', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['jsonrpc' => '2.0', 'id' => 'req-3', 'result' => []], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(404);
        self::assertSame('unknown_request', json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['code']);
    }

    /**
     * A device answering with a JSON-RPC *request* instead of a response (a "method" key, no
     * "result"/"error") must never reach the mailbox repository: App\Repository\DeviceRpcCallRepository::create()
     * would reject the id it is currently waiting on, closing the EntityManager for the rest of
     * the turn (see the repository's own docblock).
     */
    public function testARequestShapedPayloadIsRejected(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $this->createPendingCall($device, 'req-4');

        $client->request('POST', '/api/cli/rpc', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['jsonrpc' => '2.0', 'id' => 'req-4', 'method' => 'ping'], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(400);
        self::assertSame('not_a_response', json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['code']);
    }

    public function testAPayloadCarryingNeitherResultNorErrorIsRejected(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $this->createPendingCall($device, 'req-5');

        $client->request('POST', '/api/cli/rpc', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['jsonrpc' => '2.0', 'id' => 'req-5'], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(400);
        self::assertSame('not_a_response', json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['code']);
    }

    public function testAPayloadCarryingBothResultAndErrorIsRejected(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $this->createPendingCall($device, 'req-6');

        $client->request('POST', '/api/cli/rpc', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['jsonrpc' => '2.0', 'id' => 'req-6', 'result' => [], 'error' => ['code' => -1, 'message' => 'x']], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(400);
        self::assertSame('not_a_response', json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['code']);
    }

    public function testAnArrayIdIsRejected(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $this->createPendingCall($device, 'req-7');

        $client->request('POST', '/api/cli/rpc', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['jsonrpc' => '2.0', 'id' => [], 'result' => []], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(400);
        self::assertSame('missing_id', json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['code']);
    }

    public function testAnOversizedBodyIsRejected(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $this->createPendingCall($device, 'req-8');

        $oversized = str_repeat('x', 300_000);

        $client->request('POST', '/api/cli/rpc', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['jsonrpc' => '2.0', 'id' => 'req-8', 'result' => ['text' => $oversized]], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(413);
        self::assertSame('payload_too_large', json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['code']);
    }

    public function testAMissingJsonrpcVersionIsRejected(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        [$token, $device] = $this->createDevice($user);
        $this->createPendingCall($device, 'req-9');

        $client->request('POST', '/api/cli/rpc', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['id' => 'req-9', 'result' => []], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(400);
        self::assertSame('not_a_response', json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['code']);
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

    private function createPendingCall(UserDevice $device, string $requestId, bool $answered = false): DeviceRpcCall
    {
        $call = (new DeviceRpcCall())
            ->setDevice($device)
            ->setRequestId($requestId)
            ->setRequest(['jsonrpc' => '2.0', 'id' => $requestId, 'method' => 'tools/call']);

        if ($answered) {
            $call->setResponse(['jsonrpc' => '2.0', 'id' => $requestId, 'result' => []]);
        }

        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->persist($call);
        $em->flush();

        return $call;
    }
}
