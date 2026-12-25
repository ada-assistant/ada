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

namespace App\Tests\Security;

use App\Factory\UserFactory;
use App\Security\BrowserRecognition;
use App\Security\BrowserVisit;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

// PostgreSQL types its parameters, SQLite does not: forgetting browsers once passed here and failed there
#[Group('postgres')]
#[ResetDatabase]
final class BrowserRecognitionTest extends KernelTestCase
{
    public function testABrowserIsNewThenKnownAndTheFirstOfAnAccountIsNeither(): void
    {
        $ada = UserFactory::createOne();
        $grace = UserFactory::createOne();

        $first = new Request();
        self::assertSame(BrowserVisit::First, $this->recognition()->recognize($first, $ada));
        $token = $first->attributes->get(BrowserRecognition::PENDING_ATTRIBUTE);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);

        self::assertSame(BrowserVisit::Known, $this->recognition()->recognize(self::withCookie($token), $ada));
        self::assertSame(BrowserVisit::Unknown, $this->recognition()->recognize(new Request(), $ada));
        // the same browser is a separate row for each account
        self::assertSame(BrowserVisit::First, $this->recognition()->recognize(self::withCookie($token), $grace));
        self::assertSame(BrowserVisit::Known, $this->recognition()->recognize(self::withCookie($token), $grace));
    }

    public function testAMalformedCookieIsTreatedAsNone(): void
    {
        $ada = UserFactory::createOne();
        $this->recognition()->recognize(new Request(), $ada);

        $request = self::withCookie('<script>');
        self::assertSame(BrowserVisit::Unknown, $this->recognition()->recognize($request, $ada));
        self::assertNotSame('<script>', $request->attributes->get(BrowserRecognition::PENDING_ATTRIBUTE));
    }

    public function testForgettingKeepsOnlyTheBrowserOfTheRequestWhenGiven(): void
    {
        $ada = UserFactory::createOne();
        $kept = new Request();
        $this->recognition()->recognize($kept, $ada);
        $this->recognition()->recognize(new Request(), $ada);

        $this->recognition()->forget($ada, self::withCookie($kept->attributes->get(BrowserRecognition::PENDING_ATTRIBUTE)));
        self::assertSame(1, $this->rows());

        $this->recognition()->forget($ada);
        self::assertSame(0, $this->rows());
    }

    public function testAnOverlongUserAgentIsCut(): void
    {
        $request = new Request(server: ['HTTP_USER_AGENT' => str_repeat('a', 1000)]);
        $this->recognition()->recognize($request, UserFactory::createOne());

        self::assertSame(255, mb_strlen((string) self::getContainer()->get(Connection::class)->fetchOne('SELECT user_agent FROM known_browser')));
    }

    private function recognition(): BrowserRecognition
    {
        return self::getContainer()->get(BrowserRecognition::class);
    }

    private function rows(): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM known_browser');
    }

    private static function withCookie(string $token): Request
    {
        return new Request(cookies: [BrowserRecognition::COOKIE => $token]);
    }
}
