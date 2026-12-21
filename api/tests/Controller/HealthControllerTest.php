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

namespace App\Tests\Controller;

use App\Health\HeartbeatRepository;
use App\Tests\Health\HealthFixtures;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class HealthControllerTest extends WebTestCase
{
    use HealthFixtures;

    public function testLiveAnswersWithoutAskingAnythingOfTheInstance(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/health/live');

        self::assertResponseIsSuccessful();
        self::assertSame('{"status":"ok"}', $client->getResponse()->getContent());
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        self::assertCount(0, $client->getResponse()->headers->getCookies(), 'a health probe opens no session');
    }

    public function testReadyAnswersOkWhenTheInstanceCanServe(): void
    {
        $client = self::createClient();
        $this->applyEveryMigration();
        $this->createQueueTable();
        $this->forgetHealth();

        $client->request('GET', '/api/health/ready');

        self::assertResponseIsSuccessful();
        self::assertSame('{"status":"ok"}', $client->getResponse()->getContent());
    }

    public function testANotReadyInstanceAnswers503AsAProblemWithoutDetail(): void
    {
        $client = self::createClient();
        $this->forgetHealth();

        $client->request('GET', '/api/health/ready');

        self::assertResponseStatusCodeSame(503);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $body = (string) $client->getResponse()->getContent();
        self::assertSame('not_ready', json_decode($body, true, flags: \JSON_THROW_ON_ERROR)['code']);
        self::assertStringNotContainsString('migration', strtolower($body), 'a caller learns that it is down, not why');
    }

    public function testTheGlobalStateFailsWhileNoWorkerRuns(): void
    {
        $client = self::createClient();
        $this->applyEveryMigration();
        $this->createQueueTable();
        $this->forgetHealth();

        $client->request('GET', '/api/health');
        self::assertResponseStatusCodeSame(503);

        $now = new \DateTimeImmutable();
        $heartbeats = self::getContainer()->get(HeartbeatRepository::class);
        $heartbeats->beat('worker:h:background,chat,channels,scheduler_memory,scheduler_tasks', $now);
        $heartbeats->beat('gateway:h:fake', $now);
        $heartbeats->markJob('job:RunDueScheduledTasks', $now, false);
        $this->forgetHealth();

        $client->request('GET', '/api/health');
        self::assertResponseIsSuccessful();
    }
}
