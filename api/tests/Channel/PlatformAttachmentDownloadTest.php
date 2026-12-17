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

use App\Channel\ChannelRateLimited;
use App\Channel\ChannelSettings;
use App\Channel\ChannelSettingsProvider;
use App\Channel\Mattermost\MattermostClient;
use App\Channel\Slack\SlackClient;
use App\Channel\Telegram\TelegramClient;
use App\Enum\PrivacyLevel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * How each platform hands over a file someone joined to a message: where it is asked, as whom,
 * and what is refused before or while it is read.
 */
final class PlatformAttachmentDownloadTest extends TestCase
{
    private const string FILE_ID = 'abcdefghijklmnopqrstuvwxyz';

    /** @var list<array{url: string, auth: string, redirects: int|null}> */
    private array $requests = [];
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->paths, is_file(...)));
    }

    public function testMattermostServesAFileToTheBotFromTheConfiguredServer(): void
    {
        $client = new MattermostClient($this->http(new MockResponse('%PDF-1.7 …')), $this->settings('mattermost', ['base_url' => 'https://chat.example.com', 'bot_token' => 't0ken']));

        $path = $this->paths[] = $client->downloadFile(self::FILE_ID, 1000);

        self::assertSame('%PDF-1.7 …', file_get_contents($path));
        self::assertSame(['https://chat.example.com/api/v4/files/'.self::FILE_ID, 'Bearer t0ken'], [$this->requests[0]['url'], $this->requests[0]['auth']]);
    }

    public function testMattermostRefusesWhatIsNotAFileId(): void
    {
        $client = new MattermostClient($this->http(), $this->settings('mattermost', ['base_url' => 'https://chat.example.com', 'bot_token' => 't0ken']));

        try {
            $client->downloadFile('../users/me', 1000);
            self::fail('A path was accepted as a file id.');
        } catch (\RuntimeException) {
            self::assertSame([], $this->requests);
        }
    }

    public function testTelegramAsksWhereTheFileIsThenFetchesItWithoutEverNamingItsAddress(): void
    {
        $client = new TelegramClient($this->http(
            new MockResponse('{"ok": true, "result": {"file_id": "F1", "file_path": "documents/file_7.pdf"}}'),
            new MockResponse('', ['http_code' => 404]),
        ), $this->settings('telegram', ['bot_token' => '123:secret']));

        try {
            $client->downloadFile('F1', 1000);
            self::fail('A missing file was accepted.');
        } catch (\RuntimeException $e) {
            self::assertSame('https://api.telegram.org/file/bot123:secret/documents/file_7.pdf', $this->requests[1]['url']);
            self::assertStringNotContainsString('secret', $e->getMessage());
            self::assertStringNotContainsString('api.telegram.org', $e->getMessage());
        }
    }

    public function testTelegramRefusesAPathThatLeavesItsFiles(): void
    {
        $client = new TelegramClient($this->http(new MockResponse('{"ok": true, "result": {"file_path": "../bot999:other/getMe"}}')), $this->settings('telegram', ['bot_token' => '123:secret']));

        $this->expectException(\RuntimeException::class);
        try {
            $client->downloadFile('F1', 1000);
        } finally {
            self::assertCount(1, $this->requests, 'nothing is fetched');
        }
    }

    public function testSlackServesAFileFromItsOwnHostOnlyAndASignInPageIsNotAFile(): void
    {
        $client = new SlackClient($this->http(
            new MockResponse('hello', ['response_headers' => ['content-type' => 'text/plain']]),
            new MockResponse('<html>Sign in</html>', ['response_headers' => ['content-type' => 'text/html; charset=utf-8']]),
        ), $this->settings('slack', ['bot_token' => 'xoxb-bot', 'app_token' => 'xapp-app']));

        $path = $this->paths[] = $client->downloadFile('https://files.slack.com/files-pri/T1-F1/download/notes.txt', 1000);
        self::assertSame('hello', file_get_contents($path));
        self::assertSame(['Bearer xoxb-bot', 0], [$this->requests[0]['auth'], $this->requests[0]['redirects']]);

        foreach (['https://files.slack.com/files-pri/T1-F2/download/page', 'https://files.slack.com.evil.example/x', 'http://files.slack.com/x', 'https://169.254.169.254/latest'] as $i => $url) {
            try {
                $client->downloadFile($url, 1000);
                self::fail('Accepted '.$url);
            } catch (\RuntimeException) {
                self::assertCount(2, $this->requests, 'the token goes to no other host');
            }
        }
    }

    public function testADownloadStopsAtTheSizeAdaAcceptsAndAPlatformAskingToSlowDownSaysSo(): void
    {
        $client = new SlackClient($this->http(
            new MockResponse(str_repeat('x', 5000)),
            new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after' => '7']]),
        ), $this->settings('slack', ['bot_token' => 'xoxb-bot', 'app_token' => 'xapp-app']));

        try {
            $client->downloadFile('https://files.slack.com/a', 1000);
            self::fail('A file larger than the limit was accepted.');
        } catch (\RuntimeException $e) {
            self::assertNotInstanceOf(ChannelRateLimited::class, $e);
        }

        try {
            $client->downloadFile('https://files.slack.com/b', 1000);
            self::fail('A 429 was accepted.');
        } catch (ChannelRateLimited $e) {
            self::assertSame(7, $e->retryAfterSeconds);
        }
        self::assertSame([], glob(sys_get_temp_dir().'/ada-channel-*') ?: [], 'nothing is left behind');
    }

    private function http(MockResponse ...$responses): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $auth = '';
            foreach ($options['headers'] ?? [] as $header) {
                if (str_starts_with(strtolower($header), 'authorization: ')) {
                    $auth = substr($header, 15);
                }
            }
            $this->requests[] = ['url' => $url, 'auth' => $auth, 'redirects' => $options['max_redirects'] ?? null];

            return array_shift($responses) ?? new MockResponse('');
        });
    }

    /**
     * @param array<string, mixed> $options
     */
    private function settings(string $name, array $options): ChannelSettingsProvider
    {
        $settings = $this->createStub(ChannelSettingsProvider::class);
        $settings->method('for')->willReturn(new ChannelSettings($name, PrivacyLevel::PUBLIC, $options));

        return $settings;
    }
}
