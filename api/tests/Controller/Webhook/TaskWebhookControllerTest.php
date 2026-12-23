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

namespace App\Tests\Controller\Webhook;

use App\Entity\ScheduledTask;
use App\Enum\TaskTrigger;
use App\Factory\ScheduledTaskFactory;
use App\Factory\ScheduledTaskRunFactory;
use App\Factory\UserFactory;
use App\Message\RunScheduledTask;
use App\Schedule\Trigger\WebhookToken;
use App\Security\SecretCipher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class TaskWebhookControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const string TOKEN = 'Zm9vYmFyLXRva2VuLWZvci10aGUtdGVzdHMtMDAwMDAwMDA';

    private function task(bool $active = true, TaskTrigger $trigger = TaskTrigger::WEBHOOK): ScheduledTask
    {
        return ScheduledTaskFactory::new()->triggeredBy($trigger)->create(['active' => $active, 'webhookTokenHash' => WebhookToken::hash(self::TOKEN)]);
    }

    private function call(KernelBrowser $client, string $body = '{"build":"ok"}', string $token = self::TOKEN): void
    {
        $client->request('POST', '/webhooks/tasks/'.$token, server: ['CONTENT_TYPE' => 'application/json'], content: $body);
    }

    /**
     * @return array{status: int, code: string, detail: string}
     */
    private function problem(KernelBrowser $client): array
    {
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return ['status' => $client->getResponse()->getStatusCode(), 'code' => $body['code'], 'detail' => $body['detail']];
    }

    /**
     * the transport is emptied with the kernel between two requests: read it right after the call.
     *
     * @return list<RunScheduledTask>
     */
    private function queued(): array
    {
        return array_map(static fn ($envelope) => $envelope->getMessage(), self::getContainer()->get('messenger.transport.chat')->getSent());
    }

    public function testACallQueuesARunCarryingItsBodyEncrypted(): void
    {
        $client = self::createClient();
        $task = $this->task();

        $this->call($client);

        self::assertResponseStatusCodeSame(202);
        self::assertSame('', $client->getResponse()->getContent());
        $queued = $this->queued();
        self::assertCount(1, $queued);
        self::assertSame($task->getId(), $queued[0]->taskId);
        self::assertSame(TaskTrigger::WEBHOOK, $queued[0]->trigger);
        self::assertNotNull($queued[0]->scheduledFor);
        self::assertStringNotContainsString('build', (string) $queued[0]->payload);
        self::assertSame('{"build":"ok"}', self::getContainer()->get(SecretCipher::class)->decrypt((string) $queued[0]->payload));

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertNotNull(self::getContainer()->get(EntityManagerInterface::class)->find(ScheduledTask::class, $task->getId())?->getLastRunAt());
    }

    public function testNoSessionIsOpened(): void
    {
        $client = self::createClient();
        $this->task();

        $this->call($client);

        self::assertSame([], $client->getResponse()->headers->getCookies());
    }

    public function testAnEmptyBodyStartsARunWithoutPayload(): void
    {
        $client = self::createClient();
        $this->task();

        $this->call($client, '');

        self::assertResponseStatusCodeSame(202);
        self::assertNull($this->queued()[0]->payload);
    }

    public function testAnUnknownTokenAndATaskThatLeftTheWebhookAnswerTheSame404(): void
    {
        $client = self::createClient();
        $this->task(trigger: TaskTrigger::FEED);

        $this->call($client);
        $left = $this->problem($client);
        self::assertSame([], $this->queued());
        $this->call($client, token: str_repeat('x', 43));
        $unknown = $this->problem($client);

        self::assertSame(['status' => 404, 'code' => 'not_found', 'detail' => ''], $unknown);
        self::assertSame($unknown, $left);
    }

    public function testOnlyPostIsAccepted(): void
    {
        $client = self::createClient();
        $this->task();

        $client->request('GET', '/webhooks/tasks/'.self::TOKEN);

        self::assertResponseStatusCodeSame(405);
    }

    public function testTheUrlOfABlockedAccountAnswersLikeAnUnknownOne(): void
    {
        $client = self::createClient();
        ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::WEBHOOK)->create([
            'owner' => UserFactory::createOne(['isBlocked' => true]),
            'webhookTokenHash' => WebhookToken::hash(self::TOKEN),
        ]);

        $this->call($client);

        self::assertSame(['status' => 404, 'code' => 'not_found'], array_diff_key($this->problem($client), ['detail' => true]));
        self::assertSame([], $this->queued());
    }

    public function testAnInactiveTaskIsRefused(): void
    {
        $client = self::createClient();
        $this->task(active: false);

        $this->call($client);

        self::assertResponseStatusCodeSame(409);
        self::assertSame([], $this->queued());
    }

    public function testABodyOverTheLimitOrNotTextIsRefused(): void
    {
        $client = self::createClient();
        $this->task();

        $this->call($client, str_repeat('a', 16 * 1024 + 1));
        self::assertResponseStatusCodeSame(413);

        $this->call($client, "\xff\xfe\x00binary");
        self::assertResponseStatusCodeSame(400);

        self::assertSame([], $this->queued());
    }

    public function testATokenIsLimitedToTenCallsAnHour(): void
    {
        $client = self::createClient();
        $this->task();

        for ($i = 0; $i < 10; ++$i) {
            $this->call($client);
            self::assertResponseStatusCodeSame(202);
        }

        $this->call($client);

        self::assertResponseStatusCodeSame(429);
        self::assertTrue($client->getResponse()->headers->has('Retry-After'));
        self::assertSame([], $this->queued());
    }

    public function testGuessesAreLimitedByAddress(): void
    {
        $client = self::createClient();

        for ($i = 0; $i < 60; ++$i) {
            $this->call($client, token: str_repeat('x', 43));
            self::assertResponseStatusCodeSame(404);
        }

        $this->call($client, token: str_repeat('x', 43));

        self::assertResponseStatusCodeSame(429);
    }

    public function testPastTheDailyCeilingTheTaskIsSwitchedOff(): void
    {
        $client = self::createClient();
        $task = $this->task();
        ScheduledTaskRunFactory::new()->success()->many(24)->create(['task' => $task, 'triggerType' => TaskTrigger::WEBHOOK]);

        $this->call($client);

        self::assertResponseStatusCodeSame(429);
        self::assertSame([], $this->queued());
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertFalse(self::getContainer()->get(EntityManagerInterface::class)->find(ScheduledTask::class, $task->getId())?->isActive());

        $this->call($client);
        self::assertResponseStatusCodeSame(409);
    }

    public function testTwoCallsInTheSameSecondAreOneOccurrence(): void
    {
        $client = self::createClient();
        $this->task();
        self::mockTime(new \DateTimeImmutable('2026-12-10T09:00:00.100000+00:00'));

        $this->call($client);
        $first = $this->queued()[0]->scheduledFor;
        self::mockTime(new \DateTimeImmutable('2026-12-10T09:00:00.900000+00:00'));
        $this->call($client);
        $second = $this->queued()[0]->scheduledFor;

        self::assertEquals($first, $second);
        self::assertSame('000000', $first?->format('u'));
    }
}
