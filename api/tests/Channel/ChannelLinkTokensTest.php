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

namespace App\Tests\Channel;

use App\Channel\ChannelLinkTokens;
use App\Channel\ExternalUser;
use App\Channel\InboundEvent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class ChannelLinkTokensTest extends TestCase
{
    public function testATokenStandsForWhoAskedAndWorksOnce(): void
    {
        $tokens = new ChannelLinkTokens(new ArrayAdapter());
        $parked = InboundEvent::message('fake', 'e1', new ExternalUser('u1', 'Léa'), 'dm-1', true, 'Hello');

        $token = $tokens->issue('fake', new ExternalUser('u1', 'Léa'), $parked);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token);
        self::assertNotNull($tokens->peek($token));
        self::assertSame('Léa', $tokens->peek($token)->user->displayName, 'looking at it does not spend it');

        $pending = $tokens->consume($token);
        self::assertSame(['fake', 'u1', 'Hello'], [$pending?->channel, $pending?->user->id, $pending?->parked?->text]);
        self::assertNull($tokens->consume($token));
        self::assertNull($tokens->peek($token));
    }

    public function testTwoTokensAreNeverTheSameAndAGuessNamesNothing(): void
    {
        $tokens = new ChannelLinkTokens(new ArrayAdapter());

        self::assertNotSame($tokens->issue('fake', new ExternalUser('u1')), $tokens->issue('fake', new ExternalUser('u1')));
        self::assertNull($tokens->peek(str_repeat('a', 43)));
    }

    public function testATokenIsStoredHashedAndExpiresAfterTenMinutes(): void
    {
        $clock = new MockClock();
        $cache = new ArrayAdapter(clock: $clock);
        $tokens = new ChannelLinkTokens($cache);

        $token = $tokens->issue('fake', new ExternalUser('u1'));

        self::assertStringNotContainsString($token, implode(' ', array_keys($cache->getValues())));

        $clock->sleep(ChannelLinkTokens::TTL_SECONDS + 1);
        self::assertNull($tokens->peek($token));
    }
}
