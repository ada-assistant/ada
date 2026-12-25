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

namespace App\Notification;

use App\Channel\ChannelRegistry;
use App\Channel\ChannelSettingsProvider;
use App\Entity\Conversation;
use App\Entity\Notification;
use App\Entity\User;
use App\Enum\NotificationEmailPreference;
use App\Enum\NotificationImportance;
use App\Enum\NotificationKind;
use App\Enum\PrivacyLevel;
use App\Http\AppUrl;
use App\Http\UrlRedactor;
use App\Mailer\Mailer;
use App\Mercure\UserEventPublisher;
use App\Message\ChannelPrivateNotice;
use App\Repository\ChannelAccountRepository;
use App\Repository\NotificationRepository;
use App\Repository\UserPushSubscriptionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use WebPush\Notification as PushNotification;
use WebPush\StatusReport;
use WebPush\WebPush;

// runs in a session-free Messenger worker context: no HTTP session, app.user, csrf, or flash.
readonly class NotificationDispatcher
{
    private const MAX_REJECTIONS = 3;

    /**
     * @param \Closure(): WebPush $webPush
     */
    public function __construct(
        // built only to push: it refuses to exist without VAPID keys, which are optional
        #[AutowireServiceClosure('web_push.service')]
        private \Closure $webPush,
        private UserPushSubscriptionRepository $pushSubscriptionRepository,
        private LoggerInterface $logger,
        private AppUrl $appUrl,
        private Mailer $mailer,
        private EntityManagerInterface $entityManager,
        private NotificationRepository $notificationRepository,
        private UserEventPublisher $userEventPublisher,
        private ChannelAccountRepository $channelAccounts,
        private ChannelRegistry $channels,
        private ChannelSettingsProvider $channelSettings,
        private MessageBusInterface $bus,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * The inbox line is written first, so it stays whatever becomes of the push and the e-mail.
     *
     * @param string|null       $content       short body used for web push (keep concise)
     * @param string|null       $url           a path inside the SPA (`/chat/…`), never an absolute URL
     * @param bool              $emailEligible a scheduled task's outcome, which the owner's e-mail preference may also send by e-mail
     * @param Conversation|null $conversation  where it happened: reading that conversation reads the notification
     */
    public function notify(
        User $user,
        string $subject,
        ?string $content = null,
        NotificationImportance $importance = NotificationImportance::MEDIUM,
        ?string $url = null,
        bool $emailEligible = false,
        NotificationKind $kind = NotificationKind::AGENT_NOTICE,
        ?Conversation $conversation = null,
    ): void {
        $this->entityManager->persist(new Notification($user, $kind, $subject, $content, $url, $importance, $conversation));
        $this->entityManager->flush();

        try {
            $this->userEventPublisher->notification($user);
        } catch (\Throwable) {
            // already logged by the publisher; the counter is read again on the next load
        }

        // a blocked account keeps its inbox, and nothing leaves the instance for it
        if ($user->isBlocked()) {
            return;
        }

        $this->tellMessagingApps($user, $subject, $content, $url);

        $pushed = $this->deliverWebPush($user, $subject, $content, $url);

        if ($emailEligible && null !== $url && $this->shouldEmail($user, $pushed)) {
            $this->mailer->sendScheduledTask($user, $subject, $content, $this->appUrl->absolute($url));
        }
    }

    // a try asked by the owner of the subscriptions: no inbox line, no e-mail, true when one accepted it
    public function pushTest(User $user, string $subject, string $content): bool
    {
        return $this->deliverWebPush($user, $subject, $content, '/admin/diagnostics');
    }

    /**
     * In private, to the linked accounts that asked for it, and through the queue: this may run in a
     * chat worker, which never writes to a platform. A platform that is not private is told that
     * something waits, not what: a notification may carry what the memory holds.
     */
    private function tellMessagingApps(User $user, string $subject, ?string $content, ?string $url): void
    {
        try {
            foreach ($this->channelAccounts->findNotified($user) as $account) {
                $channel = $account->getChannel();
                if (!$this->channels->isActive($channel)) {
                    continue;
                }

                $link = $this->appUrl->absolute($url ?? '/notifications');
                $text = PrivacyLevel::PRIVATE === $this->channelSettings->for($channel)?->privacy
                    ? implode("\n", array_filter([$subject, $content, $link], static fn (?string $line): bool => null !== $line && '' !== trim($line)))
                    : $this->translator->trans('channel.notification.discreet', ['url' => $link], null, $user->getLocale());

                $this->bus->dispatch(new ChannelPrivateNotice($channel, $account->getExternalUserId(), $text));
            }
        } catch (\Throwable $e) {
            $this->logger->warning('A notification could not be queued for a messaging app.', ['owner_id' => $user->getId(), 'exception' => $e]);
        }
    }

    private function shouldEmail(User $user, bool $pushed): bool
    {
        if (null === $user->getEmail() || '' === $user->getEmail()) {
            return false;
        }

        return match ($user->getNotificationEmail()) {
            NotificationEmailPreference::NEVER => false,
            NotificationEmailPreference::FALLBACK => !$pushed,
            NotificationEmailPreference::ALWAYS => true,
        };
    }

    // payload shape must match what frontend/src/lib/swBadge.ts reads (data.url for click-through)
    // true when at least one subscription accepted the push
    private function deliverWebPush(User $user, string $subject, ?string $content = null, ?string $url = null): bool
    {
        $subscriptions = $this->pushSubscriptionRepository->findByUser($user);
        if ([] === $subscriptions) {
            return false;
        }

        $icon = $this->appUrl->absolute('/icons/pwa-icon-512.png');

        $unreadCount = $this->notificationRepository->countAttentionByOwner($user);

        // icon/badge dropped (not sent as null) when the asset can't be resolved
        $options = array_filter([
            'body' => $content,
            'icon' => $icon,
            'badge' => $icon,
            'data' => [
                'url' => $url ?? '/',
                // the count frontend/src/sw.ts gives navigator.setAppBadge(), distinct from options.badge (the tray icon)
                'unreadCount' => $unreadCount,
            ],
        ]);

        $payload = json_encode([
            // a declarative push (RFC 8030 marker): iOS shows it and moves the icon badge itself, without the worker
            'web_push' => 8030,
            'notification' => ['title' => $subject, 'navigate' => $this->appUrl->absolute($url ?? '/'), 'app_badge' => (string) $unreadCount] + $options,
            // what a worker installed before the declarative format reads; to drop once none is left
            'title' => $subject,
            'options' => $options,
        ], \JSON_THROW_ON_ERROR);

        $notification = PushNotification::create()
            ->withPayload($payload)
            ->highUrgency();

        $delivered = false;

        foreach ($subscriptions as $sub) {
            try {
                $report = ($this->webPush)()->send($notification, $sub);

                if ($report->isSubscriptionExpired()) {
                    $this->logger->info('Purging expired push subscription.', ['endpoint_host' => UrlRedactor::host($sub->getEndpoint()), 'endpoint_id' => UrlRedactor::fingerprint($sub->getEndpoint())]);
                    $this->pushSubscriptionRepository->removeByEndpoint($sub->getEndpoint());

                    continue;
                }

                if (!$report->isSuccess()) {
                    $status = $report instanceof StatusReport ? $report->getStatusCode() : null;
                    $context = [
                        'endpoint_host' => UrlRedactor::host($sub->getEndpoint()),
                        'endpoint_id' => UrlRedactor::fingerprint($sub->getEndpoint()),
                        'status_code' => $status,
                    ];

                    // a 400/403 may be ours (payload, VAPID), so one is not enough to give a subscription up
                    if (\in_array($status, [400, 403], true)) {
                        $rejections = $this->pushSubscriptionRepository->recordRejection($sub->getEndpoint());
                        if ($rejections >= self::MAX_REJECTIONS) {
                            $this->logger->info('Purging a push subscription the push service keeps rejecting.', $context + ['rejections' => $rejections]);
                            $this->pushSubscriptionRepository->removeByEndpoint($sub->getEndpoint());
                        } else {
                            $this->logger->warning('Web push rejected by the push service.', $context + ['rejections' => $rejections]);
                        }

                        continue;
                    }

                    $this->logger->error('Web push rejected by the push service.', $context);

                    continue;
                }

                $this->pushSubscriptionRepository->clearRejections($sub->getEndpoint());
                $this->logger->info('Web push delivered.', [
                    'endpoint_id' => UrlRedactor::fingerprint($sub->getEndpoint()),
                    'unread_count' => $unreadCount,
                ]);
                $delivered = true;
            } catch (\Throwable $e) {
                // the exception is not attached: its message may quote the endpoint
                $this->logger->warning('Web push delivery failed.', [
                    'endpoint_host' => UrlRedactor::host($sub->getEndpoint()),
                    'endpoint_id' => UrlRedactor::fingerprint($sub->getEndpoint()),
                    'error_class' => $e::class,
                    'error' => UrlRedactor::scrub($e->getMessage(), $sub->getEndpoint()),
                ]);
            }
        }

        return $delivered;
    }
}
