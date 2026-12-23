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

namespace App\Tests\Quota;

use App\Ai\Tier\Tier;
use App\Enum\UsageSource;
use App\Factory\UserFactory;
use App\Quota\ModelPricing;
use App\Quota\TokenQuotaManager;
use App\Quota\UsageEntry;
use App\Quota\UsageRecorder;
use App\Tests\Double\StaticConfigStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
#[Group('postgres')]
final class UsageRecorderTest extends KernelTestCase
{
    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function recorder(): UsageRecorder
    {
        $pricing = new ModelPricing(new StaticConfigStore([
            'platforms' => ['p' => ['base_url' => 'https://llm.example', 'api_key' => 'k']],
            'models' => ['priced' => ['platform' => 'p', 'model' => 'a', 'price' => ['input' => 1, 'output' => 2]]],
        ]));

        return new UsageRecorder($this->connection(), $pricing, new MockClock('2026-12-23 23:30:00 -02:00'), new NullLogger());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lines(): array
    {
        return $this->connection()->fetchAllAssociative('SELECT * FROM usage_record ORDER BY id');
    }

    public function testCallsOfTheSameDayAddUpOnOneLine(): void
    {
        $user = UserFactory::createOne()->getId();
        $entry = new UsageEntry($user, UsageSource::CHAT, 'fast', 'priced', 100, 10, 40, 200, 20);

        $this->recorder()->record($entry);
        $this->recorder()->record($entry);

        [$line] = $lines = $this->lines();
        self::assertCount(1, $lines);
        // the day is the UTC one
        self::assertStringStartsWith('2026-12-24', (string) $line['day']);
        self::assertSame([200, 20, 80, 400, 40, 2, 240], array_map(intval(...), [$line['input_tokens'], $line['output_tokens'], $line['cached_input_tokens'], $line['weighted_input_tokens'], $line['weighted_output_tokens'], $line['units'], $line['cost_micros']]));
    }

    public function testEveryPartOfTheKeyMakesItsOwnLine(): void
    {
        $user = UserFactory::createOne()->getId();
        $other = UserFactory::createOne()->getId();

        foreach ([[$user, UsageSource::CHAT, 'fast', 'm'], [$other, UsageSource::CHAT, 'fast', 'm'], [$user, UsageSource::SUBTASK, 'fast', 'm'], [$user, UsageSource::CHAT, 'slow', 'm'], [$user, UsageSource::CHAT, 'fast', 'n']] as $key) {
            $this->recorder()->record(new UsageEntry(...$key));
        }

        self::assertCount(5, $this->lines());
    }

    // a unique constraint does not see two null accounts as equal
    public function testTheInstanceOwnLinesAddUpToo(): void
    {
        $entry = new UsageEntry(null, UsageSource::UTILITY, '', 'unpriced', 100, 10);

        $this->recorder()->record($entry);
        $this->recorder()->record($entry);

        [$line] = $lines = $this->lines();
        self::assertCount(1, $lines);
        self::assertSame(200, (int) $line['input_tokens']);
        self::assertNull($line['cost_micros']);
    }

    public function testDeletedAccountsKeepTheirFiguresAndLoseTheirName(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('SQLite does not enforce the foreign key.');
        }
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $users = UserFactory::createMany(2);
        foreach ($users as $user) {
            $this->recorder()->record(new UsageEntry($user->getId(), UsageSource::CHAT, 'fast', 'priced', 1));
        }

        foreach ($users as $user) {
            $em->remove($user);
        }
        $em->flush();

        self::assertSame([null, null], array_column($this->lines(), 'user_id'));
    }

    public function testAFailureToRecordDoesNotReachTheCaller(): void
    {
        $this->connection()->executeStatement('DROP TABLE usage_record');

        $this->expectNotToPerformAssertions();
        $this->recorder()->record(new UsageEntry(null, UsageSource::UTILITY, '', 'm'));
    }

    public function testAFreeTierIsInTheHistoryAndNotOnTheQuota(): void
    {
        $user = UserFactory::createOne();
        $tier = new Tier('local', 'Local', '', 'p', 'm', [], 0.0, false, modelRef: 'qwen');

        self::getContainer()->get(TokenQuotaManager::class)->recordUsage($user, 1000, 50, $tier, UsageSource::SCHEDULED, 300);

        [$line] = $this->lines();
        self::assertSame(['scheduled', 'local', 'qwen', 1000, 50, 300, 0], [$line['source'], $line['tier'], $line['model'], (int) $line['input_tokens'], (int) $line['output_tokens'], (int) $line['cached_input_tokens'], (int) $line['weighted_input_tokens']]);
        self::assertSame(0, self::getContainer()->get(TokenQuotaManager::class)->getUsage($user)->inputUsed);
    }
}
