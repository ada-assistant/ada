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
use App\Entity\User;
use App\Entity\UserTokenUsage;
use App\Quota\QuotaAlert;
use App\Quota\TokenQuotaManager;
use App\Quota\UsageRecorder;
use App\Repository\UserTokenUsageRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for TokenQuotaManager token-weighting logic.
 *
 * Key invariants under test:
 *  - recordUsage() multiplies tokens by the given Tier's quotaMultiplier.
 *  - recordUsage() is a no-op when both weighted token counts are 0.
 *  - Fractional results are rounded to the nearest integer.
 */
final class TokenQuotaManagerTest extends TestCase
{
    // ──────────────────────────────────────────────────────────────
    //  Helpers
    // ──────────────────────────────────────────────────────────────

    private static function makeUser(int $id): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private static function tier(float $multiplier): Tier
    {
        return new Tier(
            name: 'fast',
            label: 'Fast',
            description: '',
            platform: 'p',
            model: 'm',
            options: [],
            quotaMultiplier: $multiplier,
            isDefault: true,
        );
    }

    private function manager(UserTokenUsageRepository $repository, EntityManagerInterface $em): TokenQuotaManager
    {
        return new TokenQuotaManager($repository, $em, $this->createStub(UsageRecorder::class), $this->createStub(QuotaAlert::class));
    }

    /**
     * @return array{input: int, output: int, raw_input: int, raw_output: int, model: string}
     */
    private static function cost(int $input, int $output): array
    {
        return ['input' => $input, 'output' => $output, 'raw_input' => 0, 'raw_output' => 0, 'model' => 'flux'];
    }

    /**
     * Builds a TokenQuotaManager whose repository captures the arguments passed to incrementTokens().
     *
     * @param array{prompt: int, completion: int}|null $captured filled by reference
     */
    private function makeManager(
        User $user,
        ?array &$captured,
    ): TokenQuotaManager {
        $usage = new UserTokenUsage($user, (new \DateTimeImmutable('first day of this month'))->format('Y-m'));
        (new \ReflectionProperty(UserTokenUsage::class, 'id'))->setValue($usage, 1);

        $repository = $this->createStub(UserTokenUsageRepository::class);
        $repository->method('findOneByUser')->willReturn($usage);
        $repository->method('incrementTokens')
            ->willReturnCallback(static function (int $userId, int $prompt, int $completion) use (&$captured): void {
                $captured = ['prompt' => $prompt, 'completion' => $completion];
            });

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('contains')->willReturn(false);
        $em->method('getUnitOfWork')->willReturn($this->createStub(\Doctrine\ORM\UnitOfWork::class));

        return $this->manager($repository, $em);
    }

    // ──────────────────────────────────────────────────────────────
    //  Tests
    // ──────────────────────────────────────────────────────────────

    public function testAnAlreadyWeightedCostIsRecordedAsIs(): void
    {
        $user = self::makeUser(1);
        $captured = null;

        $this->makeManager($user, $captured)->recordMedia($user, self::cost(0, 2000));

        $this->assertSame(['prompt' => 0, 'completion' => 2000], $captured);
    }

    public function testAZeroCostIsNotRecorded(): void
    {
        $user = self::makeUser(1);
        $captured = null;

        $this->makeManager($user, $captured)->recordMedia($user, self::cost(0, 0));

        $this->assertNull($captured);
    }

    public function testMultiplierOfOneLeavesTokensUnchanged(): void
    {
        $user = self::makeUser(1);
        $captured = null;

        $manager = $this->makeManager($user, $captured);
        $manager->recordUsage($user, 1000, 500, self::tier(1.0));

        $this->assertSame(['prompt' => 1000, 'completion' => 500], $captured);
    }

    public function testMultiplierOfTwoDoubles(): void
    {
        $user = self::makeUser(1);
        $captured = null;

        $manager = $this->makeManager($user, $captured);
        $manager->recordUsage($user, 1000, 500, self::tier(2.0));

        $this->assertSame(['prompt' => 2000, 'completion' => 1000], $captured);
    }

    public function testMultiplierOfThreeTriples(): void
    {
        $user = self::makeUser(1);
        $captured = null;

        $manager = $this->makeManager($user, $captured);
        $manager->recordUsage($user, 1000, 500, self::tier(3.0));

        $this->assertSame(['prompt' => 3000, 'completion' => 1500], $captured);
    }

    public function testFractionalResultIsRounded(): void
    {
        $user = self::makeUser(1);
        $captured = null;

        $manager = $this->makeManager($user, $captured);
        $manager->recordUsage($user, 100, 101, self::tier(1.5));

        // 100 * 1.5 = 150.0 → 150; 101 * 1.5 = 151.5 → 152
        $this->assertSame(['prompt' => 150, 'completion' => 152], $captured);
    }

    public function testRecordUsageIsNoOpWhenBothCountsAreZero(): void
    {
        $user = self::makeUser(1);

        $repository = $this->createMock(UserTokenUsageRepository::class);
        $repository->expects($this->never())->method('incrementTokens');

        $em = $this->createStub(EntityManagerInterface::class);
        $manager = $this->manager($repository, $em);

        $manager->recordUsage($user, 0, 0, self::tier(1.0));
    }

    public function testRecordUsageIsNoOpOnAFreeTier(): void
    {
        $user = self::makeUser(1);

        $repository = $this->createMock(UserTokenUsageRepository::class);
        $repository->expects($this->never())->method('incrementTokens');

        $em = $this->createStub(EntityManagerInterface::class);
        $manager = $this->manager($repository, $em);

        $manager->recordUsage($user, 1000, 500, self::tier(0.0));
    }

    public function testResetUsageDelegatesToRepositoryWithUserId(): void
    {
        $user = self::makeUser(42);

        $repository = $this->createMock(UserTokenUsageRepository::class);
        $repository->expects($this->once())
            ->method('resetTokens')
            ->with(42);

        $em = $this->createStub(EntityManagerInterface::class);
        $manager = $this->manager($repository, $em);

        $manager->resetUsage($user);
    }
}
