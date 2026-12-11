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

namespace App\Tests\Repository;

use App\Entity\UserDevice;
use App\Factory\UserFactory;
use App\Repository\DeviceRpcCallRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * device_rpc_call.request/response can carry file content read off the user's disk (Q6.1 of the
 * CLI threat model) — both columns are EncryptedStringType, so the value stored in the database
 * must never be the plaintext JSON, and pollResponse() (which reads raw DBAL to dodge the identity
 * map — see the repository's own docblock) must still hand back the decrypted JSON.
 */
#[ResetDatabase]
final class DeviceRpcCallRepositoryTest extends KernelTestCase
{
    public function testTheStoredRequestIsNotThePlaintextJson(): void
    {
        $device = $this->createDevice();
        $request = ['jsonrpc' => '2.0', 'id' => 'req-1', 'method' => 'tools/call'];

        $this->repository()->create($device, 'req-1', $request);

        $raw = $this->rawColumn($device->getId(), 'req-1', 'request');
        self::assertNotSame(json_encode($request, \JSON_THROW_ON_ERROR), $raw);
    }

    public function testPollResponseReturnsTheDecryptedJsonWhileTheStoredValueIsCiphertext(): void
    {
        $device = $this->createDevice();
        $this->repository()->create($device, 'req-2', ['jsonrpc' => '2.0', 'id' => 'req-2', 'method' => 'tools/call']);

        $response = ['jsonrpc' => '2.0', 'id' => 'req-2', 'result' => ['ok' => true]];
        $call = $this->repository()->findByDeviceAndRequestId($device, 'req-2');
        self::assertNotNull($call);
        $call->setResponse($response);
        $this->em()->flush();

        $rawResponse = $this->rawColumn($device->getId(), 'req-2', 'response');
        self::assertNotSame(json_encode($response, \JSON_THROW_ON_ERROR), $rawResponse);

        $polled = $this->repository()->pollResponse((int) $device->getId(), 'req-2');
        self::assertNotNull($polled);
        self::assertSame($response, json_decode($polled, true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testPollResponseReturnsNullWhenNoResponseIsStoredYet(): void
    {
        $device = $this->createDevice();
        $this->repository()->create($device, 'req-3', ['jsonrpc' => '2.0', 'id' => 'req-3', 'method' => 'tools/call']);

        self::assertNull($this->repository()->pollResponse((int) $device->getId(), 'req-3'));
    }

    /**
     * The SDK's own ClientState renumbers request ids from 1 on every new Mcp\Client connection
     * (App\Mcp\McpConnectionPool::reset() reconnects between Messenger messages), so a device's
     * second turn legitimately reuses "req-1" while `UNIQUE(device_id, request_id)` is permanent.
     * Without this, the second create() throws a UniqueConstraintViolationException that closes
     * the EntityManager and loses the whole turn.
     */
    public function testCreateReplacesAStaleRowForTheSameDeviceAndRequestId(): void
    {
        $device = $this->createDevice();

        $this->repository()->create($device, 'req-1', ['jsonrpc' => '2.0', 'id' => 'req-1', 'method' => 'tools/call', 'params' => ['name' => 'first_turn_tool']]);
        $this->repository()->create($device, 'req-1', ['jsonrpc' => '2.0', 'id' => 'req-1', 'method' => 'tools/call', 'params' => ['name' => 'second_turn_tool']]);

        $call = $this->repository()->findByDeviceAndRequestId($device, 'req-1');
        self::assertNotNull($call);
        self::assertSame('second_turn_tool', $call->getRequest()['params']['name']);
        self::assertFalse($call->isAnswered(), 'the fresh row must not carry the previous turn\'s stale response');
    }

    /**
     * A leftover answered-but-unpolled row (a stale request from a turn the worker gave up on)
     * must not silently hand its old response back to a brand-new request sharing the same id.
     */
    public function testCreateClearsAPreviouslyAnsweredResponseForTheReusedRequestId(): void
    {
        $device = $this->createDevice();

        $this->repository()->create($device, 'req-1', ['jsonrpc' => '2.0', 'id' => 'req-1', 'method' => 'tools/call']);
        $stale = $this->repository()->findByDeviceAndRequestId($device, 'req-1');
        self::assertNotNull($stale);
        $stale->setResponse(['jsonrpc' => '2.0', 'id' => 'req-1', 'result' => ['ok' => 'stale']]);
        $this->em()->flush();

        $this->repository()->create($device, 'req-1', ['jsonrpc' => '2.0', 'id' => 'req-1', 'method' => 'tools/call']);

        self::assertNull($this->repository()->pollResponse((int) $device->getId(), 'req-1'));
    }

    public function testDeleteAnsweredRemovesTheRow(): void
    {
        $device = $this->createDevice();
        $this->repository()->create($device, 'req-1', ['jsonrpc' => '2.0', 'id' => 'req-1', 'method' => 'tools/call']);

        $this->repository()->deleteAnswered((int) $device->getId(), 'req-1');

        self::assertNull($this->repository()->findByDeviceAndRequestId($device, 'req-1'));
    }

    private function createDevice(): UserDevice
    {
        $user = UserFactory::createOne();
        $token = 'ada_test-token-'.bin2hex(random_bytes(8));

        $device = (new UserDevice())
            ->setUser($user)
            ->setName('Test device')
            ->setSlug('test-device-'.bin2hex(random_bytes(4)))
            ->setPlatform('darwin-arm64')
            ->setTokenHash(hash('sha256', $token));

        $this->em()->persist($device);
        $this->em()->flush();

        return $device;
    }

    private function rawColumn(?int $deviceId, string $requestId, string $column): ?string
    {
        $row = $this->em()->getConnection()->fetchAssociative(
            \sprintf('SELECT %s FROM device_rpc_call WHERE device_id = ? AND request_id = ?', $column),
            [$deviceId, $requestId],
        );

        return false === $row ? null : (null === $row[$column] ? null : (string) $row[$column]);
    }

    private function repository(): DeviceRpcCallRepository
    {
        /* @var DeviceRpcCallRepository */
        return self::getContainer()->get(DeviceRpcCallRepository::class);
    }

    private function em(): EntityManagerInterface
    {
        /* @var EntityManagerInterface */
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
