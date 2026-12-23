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
use App\Factory\UserFactory;
use App\Notification\NotificationDispatcher;
use App\Quota\QuotaAlert;
use App\Quota\TokenQuotaManager;
use App\Repository\NotificationRepository;
use App\Repository\UserTokenUsageRepository;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class QuotaAlertTest extends KernelTestCase
{
    private function spend(User $user, int $input, int $output = 0): void
    {
        self::getContainer()->get(TokenQuotaManager::class)->recordUsage($user, $input, $output, new Tier('t', 'T', '', 'p', 'm', [], 1.0, true));
    }

    /**
     * @return list<array{string|null, string|null}>
     */
    private function sent(User $user): array
    {
        return array_map(
            static fn ($n): array => [$n->getTitle(), $n->getUrl()],
            self::getContainer()->get(NotificationRepository::class)->findBy(['owner' => $user]),
        );
    }

    private function user(): User
    {
        return UserFactory::createOne(['inputTokenQuota' => 1000, 'outputTokenQuota' => 100]);
    }

    public function testNothingIsSaidUnderTheThreshold(): void
    {
        $user = $this->user();

        $this->spend($user, 799, 79);

        self::assertSame([], $this->sent($user));
    }

    public function testEitherSideCrossingItIsToldOnceAMonth(): void
    {
        $user = $this->user();

        $this->spend($user, 0, 85);
        $this->spend($user, 900, 0);

        self::assertSame([['85% of your monthly quota is used', '/profile/usage']], $this->sent($user));
    }

    public function testAResetQuotaMayWarnAgain(): void
    {
        $user = $this->user();
        $this->spend($user, 800);

        self::getContainer()->get(TokenQuotaManager::class)->resetUsage($user);
        $this->spend($user, 800);

        self::assertCount(2, $this->sent($user));
    }

    public function testAThresholdOfZeroNeverSpeaks(): void
    {
        $user = $this->user();
        $container = self::getContainer();
        $alert = new QuotaAlert($container->get(UserTokenUsageRepository::class), $container->get(NotificationDispatcher::class), $container->get(TranslatorInterface::class), new NullLogger(), 0);

        $alert->check($user, 1000, 100, '2026-12');

        self::assertSame([], $this->sent($user));
    }
}
