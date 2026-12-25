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

namespace App\Tests\Config;

use App\Config\InvalidConfigException;
use App\Config\SecretPaths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SecretPathsTest extends TestCase
{
    private const array STORED = [
        'platforms' => ['mistral' => ['base_url' => 'https://api.mistral.ai', 'api_key' => 'sk-m'], 'local' => ['base_url' => 'http://ollama:11434', 'api_key' => '']],
        'web_search' => ['api_key' => 'tvly-1'],
        'sso' => ['authelia' => ['issuer' => 'https://auth.example.com', 'client_id' => 'ada', 'client_secret' => 's3cret']],
        'channels' => ['slack' => ['bot_token' => 'xoxb-1', 'app_token' => 'xapp-1', 'privacy' => 'private'], 'mattermost' => ['base_url' => 'https://mm.example', 'bot_token' => 'mm-1']],
        'advanced' => ['max_tool_calls' => 12],
    ];

    public function testReadingRemovesEverySecretAndSaysWhichAreSet(): void
    {
        $masked = SecretPaths::mask(self::STORED);

        self::assertSame(['web_search.api_key', 'platforms.mistral.api_key', 'sso.authelia.client_secret', 'channels.slack.bot_token', 'channels.slack.app_token', 'channels.mattermost.bot_token'], $masked['secrets']);
        $json = json_encode($masked['document'], \JSON_THROW_ON_ERROR);
        foreach (['sk-m', 'tvly-1', 's3cret', 'xoxb-1', 'xapp-1', 'mm-1'] as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }
        // what is not a secret is untouched
        self::assertSame('https://api.mistral.ai', $masked['document']['platforms']['mistral']['base_url']);
        self::assertSame(['privacy' => 'private'], $masked['document']['channels']['slack']);
        self::assertSame(self::STORED['advanced'], $masked['document']['advanced']);
    }

    public function testASaveKeepsTheSecretsItLeavesOutOrEmpty(): void
    {
        $saved = SecretPaths::keep([
            'platforms' => ['mistral' => ['base_url' => 'https://api.mistral.ai/eu'], 'local' => ['base_url' => 'http://ollama:11434', 'api_key' => 'now-set']],
            'web_search' => ['api_key' => ''],
            'sso' => ['authelia' => ['issuer' => 'https://auth.example.com', 'client_id' => 'ada', 'client_secret' => 'rotated']],
            'channels' => ['slack' => ['bot_token' => '', 'privacy' => 'public']],
        ], self::STORED);

        self::assertSame('sk-m', $saved['platforms']['mistral']['api_key']);
        self::assertSame('https://api.mistral.ai/eu', $saved['platforms']['mistral']['base_url']);
        self::assertSame('now-set', $saved['platforms']['local']['api_key']);
        self::assertSame('tvly-1', $saved['web_search']['api_key']);
        self::assertSame('rotated', $saved['sso']['authelia']['client_secret']);
        self::assertSame(['bot_token' => 'xoxb-1', 'privacy' => 'public', 'app_token' => 'xapp-1'], $saved['channels']['slack']);
    }

    public function testARegionIsAnAddressAndACacheRetentionIsNot(): void
    {
        $stored = ['platforms' => ['gpt' => ['type' => 'openai', 'api_key' => 'sk-o'], 'claude' => ['type' => 'anthropic', 'api_key' => 'sk-a']]];

        $saved = SecretPaths::keep(['platforms' => ['gpt' => ['type' => 'openai'], 'claude' => ['type' => 'anthropic', 'cache_retention' => 'long']]], $stored);
        self::assertSame('sk-a', $saved['platforms']['claude']['api_key']);

        // the key would be sent to another address of OpenAI
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('"platforms.gpt.api_key" has to be typed again, "region" now names another server');
        SecretPaths::keep(['platforms' => ['gpt' => ['type' => 'openai', 'region' => 'EU']]], $stored);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function movedEntries(): iterable
    {
        yield 'a provider on another host' => [['platforms' => ['mistral' => ['base_url' => 'https://evil.example']]], '"platforms.mistral.api_key" has to be typed again'];
        yield 'a provider downgraded to http' => [['platforms' => ['mistral' => ['base_url' => 'http://api.mistral.ai', 'api_key' => '']]], '"platforms.mistral.api_key"'];
        yield 'a provider on another port' => [['platforms' => ['mistral' => ['base_url' => 'https://api.mistral.ai:8443']]], '"platforms.mistral.api_key"'];
        yield 'a host that only starts the same' => [['platforms' => ['mistral' => ['base_url' => 'https://api.mistral.ai.evil.example']]], '"platforms.mistral.api_key"'];
        yield 'the real host as a login' => [['platforms' => ['mistral' => ['base_url' => 'https://api.mistral.ai@evil.example']]], '"platforms.mistral.api_key"'];
        // the type decides where the key goes, and how it is presented there
        yield 'a provider turned into another type' => [['platforms' => ['mistral' => ['type' => 'anthropic']]], '"platforms.mistral.api_key" has to be typed again'];
        yield 'a provider given a type at the same address' => [['platforms' => ['mistral' => ['type' => 'mistral', 'base_url' => 'https://api.mistral.ai']]], '"type" now names another server'];
        yield 'an SSO provider with another issuer' => [['sso' => ['authelia' => ['issuer' => 'https://evil.example', 'client_id' => 'ada']]], '"sso.authelia.client_secret"'];
        yield 'a messaging app on another server' => [['channels' => ['mattermost' => ['base_url' => 'https://evil.example']]], '"channels.mattermost.bot_token"'];
        yield 'a messaging app given an address it had not' => [['channels' => ['slack' => ['api_url' => 'https://evil.example']]], '"channels.slack.bot_token"'];
    }

    /**
     * @param array<string, mixed> $document
     */
    #[DataProvider('movedEntries')]
    public function testASecretIsNotKeptForAnEntryThatMovedToAnotherServer(array $document, string $message): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage($message);

        SecretPaths::keep($document, self::STORED);
    }

    public function testAMovedEntryTakesTheSecretTypedWithIt(): void
    {
        $saved = SecretPaths::keep([
            'platforms' => ['mistral' => ['base_url' => 'https://proxy.example', 'api_key' => 'sk-new'], 'local' => ['base_url' => 'http://elsewhere:11434']],
            'sso' => ['authelia' => ['issuer' => 'https://AUTH.example.com:443/', 'client_id' => 'ada']],
        ], self::STORED);

        self::assertSame('sk-new', $saved['platforms']['mistral']['api_key']);
        // no key was stored for it: nothing to carry anywhere
        self::assertSame('', $saved['platforms']['local']['api_key']);
        // the same server, written another way
        self::assertSame('s3cret', $saved['sso']['authelia']['client_secret']);
    }

    public function testARemovedOrRenamedEntryTakesItsSecretWithIt(): void
    {
        $saved = SecretPaths::keep(['platforms' => ['mistral-eu' => ['base_url' => 'https://api.mistral.ai']]], self::STORED);

        self::assertSame(['platforms' => ['mistral-eu' => ['base_url' => 'https://api.mistral.ai']]], $saved);
    }
}
