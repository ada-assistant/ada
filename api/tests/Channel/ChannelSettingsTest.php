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

use App\Channel\ChannelSettings;
use App\Enum\PrivacyLevel;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ChannelSettingsTest extends TestCase
{
    public function testAPlatformReadsItsOwnKeysWithTheirTypes(): void
    {
        $settings = new ChannelSettings('mattermost', PrivacyLevel::PRIVATE, ['base_url' => ' https://chat.example.com ', 'context_messages' => 5, 'allowed_channels' => ['a', 'b']]);

        self::assertSame('https://chat.example.com', $settings->required('base_url'));
        self::assertSame(5, $settings->int('context_messages'));
        self::assertSame(['a', 'b'], $settings->strings('allowed_channels'));
        self::assertSame('', $settings->string('bot_token'));
        self::assertSame(3, $settings->int('missing', 3));
        self::assertSame([], $settings->strings('missing'));
    }

    public function testAMissingRequiredKeyNamesItsPlaceInTheFile(): void
    {
        $this->expectExceptionMessage('"channels.mattermost.bot_token" is required');

        new ChannelSettings('mattermost', PrivacyLevel::PUBLIC, ['bot_token' => ' '])->required('bot_token');
    }

    #[TestWith(['string', 'a string'])]
    #[TestWith(['int', 'an integer'])]
    #[TestWith(['strings', 'a list of strings'])]
    public function testAKeyOfTheWrongTypeIsRefused(string $reader, string $expected): void
    {
        $this->expectExceptionMessage('"channels.mattermost.key" must be '.$expected);

        new ChannelSettings('mattermost', PrivacyLevel::PUBLIC, ['key' => ['nested' => true]])->{$reader}('key');
    }
}
