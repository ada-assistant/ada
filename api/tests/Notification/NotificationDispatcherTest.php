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

namespace App\Tests\Notification;

use App\Channel\ChannelRegistry;
use App\Channel\ChannelSettings;
use App\Channel\ChannelSettingsProvider;
use App\Entity\ChannelAccount;
use App\Entity\Conversation;
use App\Entity\Notification;
use App\Entity\User;
use App\Entity\UserPushSubscription;
use App\Enum\NotificationEmailPreference;
use App\Enum\NotificationImportance;
use App\Enum\NotificationKind;
use App\Enum\PrivacyLevel;
use App\Http\AppUrl;
use App\Mailer\Mailer;
use App\Mercure\UserEventPublisher;
use App\Message\ChannelPrivateNotice;
use App\Notification\NotificationDispatcher;
use App\Repository\ChannelAccountRepository;
use App\Repository\NotificationRepository;
use App\Repository\UserPushSubscriptionRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Envelope as SymfonyEnvelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use WebPush\Extension;
use WebPush\ExtensionManager;
use WebPush\NotificationInterface;
use WebPush\RequestData;
use WebPush\SubscriptionInterface;
use WebPush\WebPush;

/**
 * Runs the real web-push service over a mocked HTTP client, so a dependency update that changes
 * the report or request contract fails here rather than in a worker.
 */
#[AllowMockObjectsWithoutExpectations]
final class NotificationDispatcherTest extends TestCase
{
    private const ENDPOINT = 'https://push.example.test/secret-token';

    private UserPushSubscriptionRepository&MockObject $subscriptions;
    private LoggerInterface&MockObject $logger;
    private NotificationRepository&MockObject $notifications;
    private UserEventPublisher&MockObject $events;
    private User $user;

    /** @var list<Notification> */
    private array $persisted = [];

    /** @var list<array{method: string, url: string, body: string}> */
    private array $requests = [];

    /** @var list<RawMessage> */
    private array $sent = [];
    private bool $mailerFails = false;

    /** @var list<ChannelAccount> */
    private array $linkedAccounts = [];
    /** @var array<string, PrivacyLevel> the platforms that are set up */
    private array $platforms = [];
    /** @var list<ChannelPrivateNotice> */
    private array $queued = [];

    protected function setUp(): void
    {
        $this->subscriptions = $this->createMock(UserPushSubscriptionRepository::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->notifications = $this->createMock(NotificationRepository::class);
        $this->events = $this->createMock(UserEventPublisher::class);
        $this->user = (new User())->setEmail('jane@example.com');
    }

    public function testItDoesNothingWithoutASubscription(): void
    {
        $this->subscriptions->method('findByUser')->willReturn([]);
        $this->notifications->expects(self::never())->method('countAttentionByOwner');

        $this->dispatcher(new MockResponse(''))->notify($this->user, 'Hello');

        self::assertSame([], $this->requests);
    }

    public function testTheInboxLineIsWrittenEvenWithoutASubscription(): void
    {
        $this->subscriptions->method('findByUser')->willReturn([]);
        $conversation = new Conversation();
        $this->events->expects(self::once())->method('notification')->with($this->user);

        $this->dispatcher()->notify($this->user, str_repeat('é', 300), 'Body', NotificationImportance::HIGH, '/chat/abc', kind: NotificationKind::TASK_FAILURE, conversation: $conversation);

        self::assertCount(1, $this->persisted);
        $notification = $this->persisted[0];
        self::assertSame($this->user, $notification->getOwner());
        self::assertSame(NotificationKind::TASK_FAILURE, $notification->getKind());
        self::assertSame(255, mb_strlen($notification->getTitle()));
        self::assertSame('Body', $notification->getBody());
        self::assertSame('/chat/abc', $notification->getUrl());
        self::assertSame(NotificationImportance::HIGH, $notification->getImportance());
        self::assertSame($conversation, $notification->getConversation());
        self::assertFalse($notification->isRead());
    }

    public function testAHubFailureDoesNotKeepThePushFromLeaving(): void
    {
        $this->subscriptions->method('findByUser')->willReturn([$this->subscription()]);
        $this->events->method('notification')->willThrowException(new \RuntimeException('hub down'));

        $this->dispatcher(new MockResponse('', ['http_code' => 201]))->notify($this->user, 'Title');

        self::assertCount(1, $this->persisted);
        self::assertCount(1, $this->requests);
    }

    public function testTheBadgeCountsEachSubjectOnce(): void
    {
        $this->subscriptions->method('findByUser')->willReturn([$this->subscription()]);
        $this->notifications->method('countAttentionByOwner')->willReturn(1);
        $this->notifications->expects(self::never())->method('countUnreadByOwner');

        $this->dispatcher(new MockResponse('', ['http_code' => 201]))->notify($this->user, 'Title');

        $payload = json_decode($this->requests[0]['body'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(1, $payload['options']['data']['unreadCount']);
    }

    public function testItPostsThePayloadTheServiceWorkerReads(): void
    {
        $this->subscriptions->method('findByUser')->willReturn([$this->subscription()]);
        $this->notifications->method('countAttentionByOwner')->willReturn(3);

        $this->dispatcher(new MockResponse('', ['http_code' => 201]))->notify($this->user, 'Title', 'Body', url: '/chat/abc');

        self::assertCount(1, $this->requests);
        self::assertSame('POST', $this->requests[0]['method']);
        self::assertSame(self::ENDPOINT, $this->requests[0]['url']);
        $payload = json_decode($this->requests[0]['body'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('Title', $payload['title']);
        self::assertSame('Body', $payload['options']['body']);
        self::assertSame('http://example.com/icons/pwa-icon-512.png', $payload['options']['icon']);
        self::assertSame(['url' => '/chat/abc', 'unreadCount' => 3], $payload['options']['data']);
    }

    public function testThePushIsDeclarativeSoThatTheSystemMovesTheIconBadge(): void
    {
        $this->subscriptions->method('findByUser')->willReturn([$this->subscription()]);
        $this->notifications->method('countAttentionByOwner')->willReturn(2);

        $this->dispatcher(new MockResponse('', ['http_code' => 201]))->notify($this->user, 'Title', 'Body', url: '/chat/abc');

        $payload = json_decode($this->requests[0]['body'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(8030, $payload['web_push']);
        self::assertArrayNotHasKey('mutable', $payload);
        self::assertSame([
            'title' => 'Title',
            'navigate' => 'http://example.com/chat/abc',
            'app_badge' => '2',
            'body' => 'Body',
            'icon' => 'http://example.com/icons/pwa-icon-512.png',
            'badge' => 'http://example.com/icons/pwa-icon-512.png',
            'data' => ['url' => '/chat/abc', 'unreadCount' => 2],
        ], $payload['notification']);
    }

    public function testTheDeliveredPushLogsTheBadgeCountItCarried(): void
    {
        $this->subscriptions->method('findByUser')->willReturn([$this->subscription()]);
        $this->notifications->method('countAttentionByOwner')->willReturn(4);
        $this->logger->expects(self::once())->method('info')->with(
            'Web push delivered.',
            self::callback(static fn (array $context): bool => 4 === $context['unread_count']
                && !str_contains(json_encode($context, \JSON_THROW_ON_ERROR), 'secret-token')),
        );

        $this->dispatcher(new MockResponse('', ['http_code' => 201]))->notify($this->user, 'Title');
    }

    public function testTheClickThroughUrlDefaultsToTheRoot(): void
    {
        $this->subscriptions->method('findByUser')->willReturn([$this->subscription()]);

        $this->dispatcher(new MockResponse('', ['http_code' => 201]))->notify($this->user, 'Title');

        $payload = json_decode($this->requests[0]['body'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('/', $payload['options']['data']['url']);
        self::assertArrayNotHasKey('body', $payload['options']);
    }

    public function testAnExpiredSubscriptionIsPurged(): void
    {
        $this->subscriptions->method('findByUser')->willReturn([$this->subscription()]);
        $this->subscriptions->expects(self::once())->method('removeByEndpoint')->with(self::ENDPOINT);
        $this->logger->expects(self::once())->method('info');
        $this->logger->expects(self::never())->method('error');

        $this->dispatcher(new MockResponse('', ['http_code' => 410]))->notify($this->user, 'Title');
    }

    public function testARejectionIsLoggedWithoutTheEndpointAndKeepsTheSubscription(): void
    {
        $this->subscriptions->method('findByUser')->willReturn([$this->subscription()]);
        $this->subscriptions->expects(self::once())->method('recordRejection')->with(self::ENDPOINT)->willReturn(1);
        $this->subscriptions->expects(self::never())->method('removeByEndpoint');
        $this->logger->expects(self::once())->method('warning')->with(
            'Web push rejected by the push service.',
            self::callback(static fn (array $context): bool => 'push.example.test' === $context['endpoint_host']
                && 400 === $context['status_code']
                && 1 === $context['rejections']
                && !str_contains(json_encode($context, \JSON_THROW_ON_ERROR), 'secret-token')),
        );
        $this->logger->expects(self::never())->method('error');

        $this->dispatcher(new MockResponse('', ['http_code' => 400]))->notify($this->user, 'Title');
    }

    public function testASubscriptionRejectedThreeTimesInARowIsPurged(): void
    {
        $this->subscriptions->method('findByUser')->willReturn([$this->subscription()]);
        $this->subscriptions->method('recordRejection')->willReturn(3);
        $this->subscriptions->expects(self::once())->method('removeByEndpoint')->with(self::ENDPOINT);
        $this->logger->expects(self::never())->method('error');

        $this->dispatcher(new MockResponse('', ['http_code' => 403]))->notify($this->user, 'Title');
    }

    public function testADeliveredPushClearsThePreviousRejections(): void
    {
        $this->subscriptions->method('findByUser')->willReturn([$this->subscription()]);
        $this->subscriptions->expects(self::once())->method('clearRejections')->with(self::ENDPOINT);

        $this->dispatcher(new MockResponse('', ['http_code' => 201]))->notify($this->user, 'Title');
    }

    public function testARefusalThatMayBeOursIsAnErrorAndNeverCounted(): void
    {
        $this->subscriptions->method('findByUser')->willReturn([$this->subscription()]);
        $this->subscriptions->expects(self::never())->method('recordRejection');
        $this->subscriptions->expects(self::never())->method('removeByEndpoint');
        $this->logger->expects(self::once())->method('error')->with(
            'Web push rejected by the push service.',
            self::callback(static fn (array $context): bool => 401 === $context['status_code']),
        );

        $this->dispatcher(new MockResponse('', ['http_code' => 401]))->notify($this->user, 'Title');
    }

    public function testATransportFailureIsLoggedAndDoesNotStopTheOtherSubscriptions(): void
    {
        $second = $this->subscription('https://push.example.test/second');
        $this->subscriptions->method('findByUser')->willReturn([$this->subscription(), $second]);
        $this->logger->expects(self::once())->method('warning')->with(
            'Web push delivery failed.',
            self::callback(static fn (array $context): bool => !str_contains(json_encode($context, \JSON_THROW_ON_ERROR), 'secret-token')),
        );

        $this->dispatcher(new MockResponse('', ['error' => 'connection refused to '.self::ENDPOINT]), new MockResponse('', ['http_code' => 201]))
            ->notify($this->user, 'Title');

        self::assertSame('https://push.example.test/second', $this->requests[1]['url'] ?? null);
    }

    private function subscription(string $endpoint = self::ENDPOINT): UserPushSubscription
    {
        return (new UserPushSubscription())->setUser($this->user)->setEndpoint($endpoint)->setP256dh('p')->setAuth('a');
    }

    // the real extensions encrypt for the browser's keys; the test only needs the payload as the body
    private function plainPayload(): Extension
    {
        return new class implements Extension {
            public function process(RequestData $requestData, NotificationInterface $notification, SubscriptionInterface $subscription): void
            {
                $requestData->setBody($notification->getPayload());
            }
        };
    }

    /** @return iterable<string, array{NotificationEmailPreference, string, bool}> */
    public static function emailMatrix(): iterable
    {
        foreach ([
            [NotificationEmailPreference::NEVER, 'with push', false],
            [NotificationEmailPreference::NEVER, 'without push', false],
            [NotificationEmailPreference::FALLBACK, 'with push', false],
            [NotificationEmailPreference::FALLBACK, 'without push', true],
            [NotificationEmailPreference::FALLBACK, 'failing push', true],
            [NotificationEmailPreference::ALWAYS, 'with push', true],
            [NotificationEmailPreference::ALWAYS, 'without push', true],
        ] as [$preference, $push, $expected]) {
            yield $preference->value.' '.$push => [$preference, $push, $expected];
        }
    }

    #[DataProvider('emailMatrix')]
    public function testScheduledTaskEmailFollowsThePreference(NotificationEmailPreference $preference, string $push, bool $expected): void
    {
        $this->user->setNotificationEmail($preference)->setLocale('fr');
        $this->subscriptions->method('findByUser')->willReturn('without push' === $push ? [] : [$this->subscription()]);
        $response = 'failing push' === $push ? new MockResponse('', ['http_code' => 500]) : new MockResponse('', ['http_code' => 201]);

        $this->dispatcher($response)->notify($this->user, 'Daily briefing done', 'Short body', url: '/chat/abc', emailEligible: true);

        self::assertCount($expected ? 1 : 0, $this->sent);
        if ($expected) {
            $email = $this->sent[0];
            self::assertInstanceOf(TemplatedEmail::class, $email);
            self::assertSame('Daily briefing done', $email->getSubject());
            self::assertSame('jane@example.com', $email->getTo()[0]->getAddress());
            self::assertSame('fr', $email->getLocale());
            self::assertSame('http://example.com/chat/abc', $email->getContext()['url']);
            self::assertSame('Short body', $email->getContext()['body']);
            self::assertSame('fr', $email->getContext()['locale']);
        }
    }

    public function testAnExpiredSubscriptionCountsAsNoPush(): void
    {
        $this->user->setNotificationEmail(NotificationEmailPreference::FALLBACK);
        $this->subscriptions->method('findByUser')->willReturn([$this->subscription()]);

        $this->dispatcher(new MockResponse('', ['http_code' => 410]))->notify($this->user, 'Done', url: '/chat/abc', emailEligible: true);

        self::assertCount(1, $this->sent);
    }

    public function testOtherNotificationsNeverSendAnEmail(): void
    {
        $this->user->setNotificationEmail(NotificationEmailPreference::ALWAYS);
        $this->subscriptions->method('findByUser')->willReturn([]);

        $this->dispatcher()->notify($this->user, 'Device approved', url: '/devices');

        self::assertSame([], $this->sent);
    }

    public function testNoEmailWithoutAnAddress(): void
    {
        $this->user->setEmail('')->setNotificationEmail(NotificationEmailPreference::ALWAYS);
        $this->subscriptions->method('findByUser')->willReturn([]);

        $this->dispatcher()->notify($this->user, 'Done', url: '/chat/abc', emailEligible: true);

        self::assertSame([], $this->sent);
    }

    public function testASmtpFailureIsLoggedAsAWarningAndNeverThrown(): void
    {
        $this->user->setNotificationEmail(NotificationEmailPreference::ALWAYS);
        $this->subscriptions->method('findByUser')->willReturn([]);
        $this->mailerFails = true;
        $this->logger->expects(self::once())->method('warning')
            ->with('A scheduled task e-mail could not be sent.', self::callback(static fn (array $context): bool => !str_contains(json_encode($context, \JSON_THROW_ON_ERROR), 'jane@example.com')));

        $this->dispatcher()->notify($this->user, 'Done', url: '/chat/abc', emailEligible: true);

        self::assertSame([], $this->sent);
    }

    public function testALinkedAccountThatAskedForItIsToldInPrivateThroughTheQueue(): void
    {
        $this->subscriptions->method('findByUser')->willReturn([]);
        $this->platforms = ['chat' => PrivacyLevel::PRIVATE, 'elsewhere' => PrivacyLevel::PUBLIC];
        $this->linkedAccounts = [
            (new ChannelAccount($this->user, 'chat', 'u1'))->setNotifications(true),
            (new ChannelAccount($this->user, 'elsewhere', 'u2'))->setNotifications(true),
            (new ChannelAccount($this->user, 'gone', 'u3'))->setNotifications(true),
        ];

        $this->dispatcher()->notify($this->user, 'Weekly watch', 'Three new articles.', url: '/chat/abc');

        self::assertEquals([
            // a platform trusted like Ada itself reads the notification
            new ChannelPrivateNotice('chat', 'u1', "Weekly watch\nThree new articles.\nhttp://example.com/chat/abc"),
            // any other only learns that one waits; one that is no longer set up learns nothing
            new ChannelPrivateNotice('elsewhere', 'u2', 'channel.notification.discreet'),
        ], $this->queued);
        self::assertCount(1, $this->persisted, 'the inbox stays the source');
    }

    public function testABlockedAccountKeepsItsInboxAndNothingLeavesForIt(): void
    {
        $this->user->setIsBlocked(true)->setNotificationEmail(NotificationEmailPreference::ALWAYS);
        $this->subscriptions->method('findByUser')->willReturn([$this->subscription()]);
        $this->platforms = ['chat' => PrivacyLevel::PRIVATE];
        $this->linkedAccounts = [(new ChannelAccount($this->user, 'chat', 'u1'))->setNotifications(true)];

        $this->dispatcher(new MockResponse('', ['http_code' => 201]))->notify($this->user, 'Weekly watch', 'Body', url: '/chat/abc', emailEligible: true);

        self::assertCount(1, $this->persisted);
        self::assertSame([], $this->requests);
        self::assertSame([], $this->queued);
        self::assertSame([], $this->sent);
    }

    public function testAQueueThatRefusesDoesNotKeepThePushFromLeaving(): void
    {
        $this->subscriptions->method('findByUser')->willReturn([$this->subscription()]);
        $this->platforms = ['chat' => PrivacyLevel::PRIVATE];
        $this->linkedAccounts = [(new ChannelAccount($this->user, 'chat', 'boom'))->setNotifications(true)];

        $this->dispatcher(new MockResponse('', ['http_code' => 201]))->notify($this->user, 'Done');

        self::assertCount(1, $this->requests);
    }

    private function dispatcher(MockResponse ...$responses): NotificationDispatcher
    {
        $queue = $responses;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$queue): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => $options['body']];

            return array_shift($queue) ?? new MockResponse('');
        });

        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext(host: 'example.com'));

        $mailer = new class(function (RawMessage $message): void {
            if ($this->mailerFails) {
                throw new TransportException('smtp down for jane@example.com');
            }
            $this->sent[] = $message;
        }) implements MailerInterface {
            public function __construct(private \Closure $onSend)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                ($this->onSend)($message);
            }
        };
        $translator = $this->createStub(TranslatorInterface::class);
        $appUrl = new AppUrl($router);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            \assert($entity instanceof Notification);
            $this->persisted[] = $entity;
        });

        $accounts = $this->createStub(ChannelAccountRepository::class);
        $accounts->method('findNotified')->willReturnCallback(fn (): array => $this->linkedAccounts);
        $settings = $this->createStub(ChannelSettingsProvider::class);
        $settings->method('for')->willReturnCallback(fn (string $name): ?ChannelSettings => isset($this->platforms[$name]) ? new ChannelSettings($name, $this->platforms[$name], []) : null);
        $translator->method('trans')->willReturnArgument(0);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): SymfonyEnvelope {
            \assert($message instanceof ChannelPrivateNotice);
            if ('boom' === $message->externalUserId) {
                throw new \RuntimeException('The queue is down.');
            }
            $this->queued[] = $message;

            return new SymfonyEnvelope($message);
        });

        return new NotificationDispatcher(
            fn (): WebPush => new WebPush($client, ExtensionManager::create()->add($this->plainPayload())),
            $this->subscriptions,
            $this->logger,
            $appUrl,
            new Mailer($mailer, $translator, $appUrl, 'en', $this->logger),
            $entityManager,
            $this->notifications,
            $this->events,
            $accounts,
            new ChannelRegistry([], [], [], $settings),
            $settings,
            $bus,
            $translator,
        );
    }
}
