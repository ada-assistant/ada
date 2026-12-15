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

namespace App\Tests\Channel\Mattermost;

use App\Channel\ChannelRegistry;
use App\Channel\ChannelSettings;
use App\Channel\ChannelSettingsProvider;
use App\Channel\InboundEvent;
use App\Channel\Mattermost\MattermostClient;
use App\Entity\ChannelAccount;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Enum\ConversationSurface;
use App\Enum\PrivacyLevel;
use App\Factory\UserFactory;
use App\Message\ChannelInbound;
use App\Tests\Controller\Api\Web\WebApiTestTrait;
use App\Tests\Double\FakeAgent;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The whole loop against a real Mattermost server (`make api-test-mattermost`): the gateway hears
 * what people post, the handlers run as the workers would, and what Ada answers is read back from
 * the server. Only the model is a double. Skipped without MATTERMOST_TEST_URL.
 */
#[Group('mattermost')]
#[ResetDatabase]
final class MattermostLiveTest extends WebTestCase
{
    use WebApiTestTrait;

    // of a throwaway server that holds nothing else
    private const string PASSWORD = 'Throwaway-passw0rd!';
    private const int BOOT_SECONDS = 300;
    private const int HEAR_SECONDS = 30;

    private HttpClientInterface $http;
    private string $url;
    private string $admin;

    protected function setUp(): void
    {
        $url = $_SERVER['MATTERMOST_TEST_URL'] ?? getenv('MATTERMOST_TEST_URL');
        if (!\is_string($url) || '' === $url) {
            self::markTestSkipped('MATTERMOST_TEST_URL is not set: run "make api-test-mattermost".');
        }

        $this->url = rtrim($url, '/');
        $this->http = HttpClient::create(['timeout' => 15]);
        $this->waitForTheServer();
        $this->admin = $this->signInAsTheAdministrator();
    }

    public function testAPersonLinksTheirAccountThenAdaAnswersInPrivateAndInAChannel(): void
    {
        $run = bin2hex(random_bytes(4));
        $team = $this->mm($this->admin, 'POST', '/teams', ['name' => 'team-'.$run, 'display_name' => 'Team', 'type' => 'O'])['id'];
        $bot = $this->mm($this->admin, 'POST', '/bots', ['username' => 'ada-'.$run, 'display_name' => 'Ada'])['user_id'];
        $botToken = $this->mm($this->admin, 'POST', '/users/'.$bot.'/tokens', ['description' => 'test'])['token'];
        [$lea, $leaToken] = $this->person('lea-'.$run, 'Léa', 'Martin');
        [$marc, $marcToken] = $this->person('marc-'.$run, 'Marc', 'Dupont');
        $town = $this->mm($this->admin, 'POST', '/channels', ['team_id' => $team, 'name' => 'town-'.$run, 'display_name' => 'Town', 'type' => 'O'])['id'];
        foreach ([$bot, $lea, $marc] as $member) {
            $this->mm($this->admin, 'POST', '/teams/'.$team.'/members', ['team_id' => $team, 'user_id' => $member]);
            $this->mm($this->admin, 'POST', '/channels/'.$town.'/members', ['user_id' => $member]);
        }
        $dm = $this->mm($leaToken, 'POST', '/channels/direct', [$lea, $bot])['id'];

        $client = $this->ada($botToken);

        // someone Ada does not know gets a link, in private, and no answer
        $events = $this->hear(fn () => $this->post($leaToken, $dm, 'Hello Ada'));
        self::assertCount(1, $events);
        self::assertTrue($events[0]->direct);
        self::assertSame([$lea, 'Hello Ada'], [$events[0]->user->id, $events[0]->text]);
        $this->work();

        $said = $this->saidBy($bot, $leaToken, $dm);
        self::assertCount(1, $said);
        self::assertSame(1, preg_match('#/channels/link\?token=([A-Za-z0-9_-]{43})#', $said[0]['message'], $link));
        self::assertSame(0, $this->em()->getRepository(Conversation::class)->count([]));

        // confirmed in the web app: the account is linked and the message that waited is answered
        $user = UserFactory::createOne(['email' => 'user@example.com']);
        $this->api($client, 'POST', '/api/web/login', ['username' => 'user@example.com', 'password' => 'password']);
        self::assertResponseIsSuccessful();
        $this->api($client, 'POST', '/api/web/channels/link', ['token' => $link[1]]);
        self::assertResponseIsSuccessful();
        $this->work();

        $account = $this->em()->getRepository(ChannelAccount::class)->findOneBy(['channel' => MattermostClient::NAME, 'externalUserId' => $lea]);
        self::assertSame($user->getId(), $account?->getUser()->getId());
        self::assertSame(
            ['Your account is linked. You can talk to me here.', FakeAgent::ANSWER],
            \array_slice(array_column($this->saidBy($bot, $leaToken, $dm), 'message'), 1),
        );

        // a file joined to a message is fetched from the server and read like an upload
        $file = $this->upload($leaToken, $dm, 'notes.txt', 'The door code is 4812.');
        $events = $this->hear(fn () => $this->post($leaToken, $dm, 'Read this', fileIds: [$file]));
        self::assertSame(['notes.txt'], array_map(static fn ($attachment): string => $attachment->name, $events[0]->attachments));
        $this->work();

        $read = $this->lastQuestion();
        self::assertSame(ConversationSurface::DIRECT, $read->getConversation()?->getSurface());
        self::assertCount(1, $read->getAttachments());
        self::assertStringContainsString('The door code is 4812.', (string) $read->getAttachments()->first()->getExtractedText());
        self::assertSame(FakeAgent::ANSWER, $this->saidBy($bot, $leaToken, $dm)[3]['message'] ?? null);

        // what is not addressed to Ada in a channel never reaches it; a mention in the thread does, with what was said before
        $root = $this->post($marcToken, $town, 'The meeting moved to Thursday.');
        $events = $this->hear(fn () => $this->post($leaToken, $town, '@ada-'.$run.' when is the meeting?', $root));
        self::assertCount(1, $events);
        self::assertFalse($events[0]->direct);
        self::assertSame($lea, $events[0]->user->id);
        $this->work();

        $asked = $this->lastQuestion();
        self::assertSame(ConversationSurface::SHARED, $asked->getConversation()?->getSurface());
        self::assertSame($user->getId(), $asked->getConversation()->getOwner()?->getId());
        self::assertSame('Léa Martin', $asked->getAuthorName());
        self::assertStringContainsString('when is the meeting?', (string) $asked->getContent());
        self::assertStringContainsString('[Marc Dupont] The meeting moved to Thursday.', (string) $asked->getContent());

        $answers = array_values(array_filter($this->saidBy($bot, $leaToken, $town), static fn (array $post): bool => $post['root_id'] === $root));
        self::assertSame([FakeAgent::ANSWER], array_column($answers, 'message'));
    }

    /**
     * Ada set up with that bot. The kernel is kept for the whole test: a reboot would bring back the settings of config.test.json.
     */
    private function ada(string $botToken): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();

        self::getContainer()->set(ChannelSettingsProvider::class, new class($this->url, $botToken) extends ChannelSettingsProvider {
            public function __construct(
                private readonly string $url,
                #[\SensitiveParameter]
                private readonly string $botToken,
            ) {
            }

            public function all(): array
            {
                return [MattermostClient::NAME => new ChannelSettings(MattermostClient::NAME, PrivacyLevel::PUBLIC, ['base_url' => $this->url, 'bot_token' => $this->botToken])];
            }

            public function reset(): void
            {
            }
        });
        self::getContainer()->get('cache.app')->clear();
        self::getContainer()->get('cache.rate_limiter')->clear();

        return $client;
    }

    /**
     * What the gateway emits while $act happens on the server, queued the way `ada:channels:listen` queues it.
     *
     * @param \Closure(): mixed $act
     *
     * @return list<InboundEvent>
     */
    private function hear(\Closure $act, int $expected = 1): array
    {
        $gateway = self::getContainer()->get(ChannelRegistry::class)->gateway(MattermostClient::NAME);
        self::assertNotNull($gateway);
        $bus = self::getContainer()->get(MessageBusInterface::class);

        $events = [];
        $polls = 0;
        $deadline = time() + self::HEAR_SECONDS;
        $gateway->listen(
            static function (InboundEvent $event) use (&$events, $bus): void {
                $events[] = $event;
                $bus->dispatch(new ChannelInbound($event));
            },
            static function () use (&$events, &$polls, $act, $expected, $deadline): bool {
                // the second poll: the server has answered the authentication by then
                if (1 === $polls++) {
                    $act();
                }

                return \count($events) >= $expected || time() >= $deadline;
            },
        );

        return $events;
    }

    // what the chat and channels workers would do, until nothing is left that is due now
    private function work(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);

        for ($pass = 0; $pass < 20; ++$pass) {
            $handled = 0;
            foreach (['channels', 'chat', 'background'] as $name) {
                $transport = self::getContainer()->get('messenger.transport.'.$name);
                foreach ($transport->get() as $envelope) {
                    $bus->dispatch($envelope->with(new ReceivedStamp($name)));
                    $transport->ack($envelope);
                    ++$handled;
                }
            }
            if (0 === $handled) {
                return;
            }
        }

        self::fail('The queues never emptied.');
    }

    private function lastQuestion(): ChatMessage
    {
        $this->em()->clear();
        $message = $this->em()->getRepository(ChatMessage::class)->findOneBy(['role' => 'user'], ['id' => 'DESC']);
        self::assertNotNull($message);

        return $message;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function waitForTheServer(): void
    {
        $deadline = time() + self::BOOT_SECONDS;
        do {
            try {
                if (200 === $this->http->request('GET', $this->url.'/api/v4/system/ping', ['timeout' => 5])->getStatusCode()) {
                    return;
                }
            } catch (\Throwable) {
                // not listening yet
            }
            sleep(2);
        } while (time() < $deadline);

        self::fail('Mattermost did not start at '.$this->url.'.');
    }

    private function signInAsTheAdministrator(): string
    {
        $credentials = ['login_id' => 'admin@example.com', 'password' => self::PASSWORD];
        $response = $this->http->request('POST', $this->url.'/api/v4/users/login', ['json' => $credentials]);
        if (200 !== $response->getStatusCode()) {
            // the first account of a server administers it
            $this->http->request('POST', $this->url.'/api/v4/users', ['json' => ['email' => 'admin@example.com', 'username' => 'admin', 'password' => self::PASSWORD]])->getContent();
            $response = $this->http->request('POST', $this->url.'/api/v4/users/login', ['json' => $credentials]);
        }

        return $response->getHeaders()['token'][0];
    }

    /**
     * @return array{string, string} the id of a new person and the token of their session
     */
    private function person(string $username, string $firstName, string $lastName): array
    {
        $id = $this->mm($this->admin, 'POST', '/users', ['email' => $username.'@example.com', 'username' => $username, 'password' => self::PASSWORD, 'first_name' => $firstName, 'last_name' => $lastName])['id'];
        $session = $this->http->request('POST', $this->url.'/api/v4/users/login', ['json' => ['login_id' => $username, 'password' => self::PASSWORD]]);

        return [$id, $session->getHeaders()['token'][0]];
    }

    /**
     * @param list<string> $fileIds
     *
     * @return string the id of the post
     */
    private function post(string $token, string $channelId, string $message, string $rootId = '', array $fileIds = []): string
    {
        return $this->mm($token, 'POST', '/posts', ['channel_id' => $channelId, 'message' => $message, 'root_id' => $rootId, 'file_ids' => $fileIds])['id'];
    }

    private function upload(string $token, string $channelId, string $name, string $content): string
    {
        $response = $this->http->request('POST', $this->url.'/api/v4/files', ['auth_bearer' => $token, 'query' => ['channel_id' => $channelId, 'filename' => $name], 'headers' => ['Content-Type' => 'application/octet-stream'], 'body' => $content]);

        return $response->toArray()['file_infos'][0]['id'];
    }

    /**
     * @return list<array{id: string, message: string, root_id: string}> what that account posted in the channel, oldest first
     */
    private function saidBy(string $userId, string $token, string $channelId): array
    {
        $posts = array_values($this->mm($token, 'GET', '/channels/'.$channelId.'/posts')['posts']);
        usort($posts, static fn (array $a, array $b): int => $a['create_at'] <=> $b['create_at']);

        return array_values(array_filter($posts, static fn (array $post): bool => $post['user_id'] === $userId));
    }

    /**
     * @param array<mixed>|null $json
     *
     * @return array<mixed>
     */
    private function mm(string $token, string $method, string $path, ?array $json = null): array
    {
        return $this->http->request($method, $this->url.'/api/v4'.$path, ['auth_bearer' => $token] + (null === $json ? [] : ['json' => $json]))->toArray();
    }
}
