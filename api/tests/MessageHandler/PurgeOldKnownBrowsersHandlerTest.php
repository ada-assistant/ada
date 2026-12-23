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

namespace App\Tests\MessageHandler;

use App\Factory\UserFactory;
use App\Message\PurgeOldKnownBrowsers;
use App\MessageHandler\PurgeOldKnownBrowsersHandler;
use App\Repository\KnownBrowserRepository;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class PurgeOldKnownBrowsersHandlerTest extends KernelTestCase
{
    public function testABrowserNotSeenForLongerThanItsCookieLastsIsForgotten(): void
    {
        $user = UserFactory::createOne();
        $browsers = self::getContainer()->get(KnownBrowserRepository::class);
        $browsers->add($user, hash('sha256', 'old'), new \DateTimeImmutable('-401 days'), null);
        $browsers->add($user, hash('sha256', 'recent'), new \DateTimeImmutable('-399 days'), null);

        (self::getContainer()->get(PurgeOldKnownBrowsersHandler::class))(new PurgeOldKnownBrowsers());

        self::assertSame([hash('sha256', 'recent')], self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT token_hash FROM known_browser'));
    }
}
