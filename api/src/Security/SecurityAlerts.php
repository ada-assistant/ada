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

namespace App\Security;

use App\Entity\User;
use App\Entity\UserDevice;
use App\Enum\NotificationImportance;
use App\Enum\NotificationKind;
use App\Http\RequestOrigin;
use App\Mailer\Mailer;
use App\Notification\NotificationDispatcher;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Tells an account's owner what changed about who can get into it: a line in the inbox and an e-mail,
 * which nothing turns off (a stolen session would do so first). Call it once the act is committed: an
 * alert that fails is logged and never undoes it.
 */
final readonly class SecurityAlerts
{
    private const string SECURITY_PAGE = '/profile/security';
    private const string DEVICES_PAGE = '/profile/devices';

    public function __construct(
        private NotificationDispatcher $notifications,
        private Mailer $mailer,
        private TranslatorInterface $translator,
        private RequestStack $requests,
        private ClockInterface $clock,
        #[Autowire('%kernel.default_locale%')]
        private string $defaultLocale,
        private LoggerInterface $logger,
    ) {
    }

    public function passwordChanged(User $user): void
    {
        $locale = $user->getLocale();

        $this->alert(
            $user,
            'password_changed',
            $this->translator->trans('notification.password.changed.subject', locale: $locale),
            $this->translator->trans('notification.password.changed.content', locale: $locale),
            $this->translator->trans('email.security.advice', locale: $locale),
            self::SECURITY_PAGE,
            $user->getEmail(),
            byOwner: true,
        );
    }

    /**
     * The e-mail goes to the previous address: the new one may be someone else's.
     */
    public function emailChanged(User $user, string $previousEmail, ?User $actor): void
    {
        $locale = $user->getLocale();
        $byOwner = null !== $actor && $actor->getId() === $user->getId();

        $this->alert(
            $user,
            'email_changed',
            $this->translator->trans('notification.email.changed.subject', locale: $locale),
            $byOwner
                ? $this->translator->trans('notification.email.changed.content', locale: $locale)
                : $this->translator->trans('notification.email.changed.content_by_admin', locale: $locale),
            $this->translator->trans('email.security.advice_previous_address', locale: $locale),
            self::SECURITY_PAGE,
            $previousEmail,
            $byOwner,
            // whoever reads the previous address may not be able to sign in any more
            linkInEmail: false,
        );
    }

    public function newBrowser(User $user): void
    {
        $locale = $user->getLocale();

        $this->alert(
            $user,
            'new_browser',
            $this->translator->trans('notification.browser.new.subject', locale: $locale),
            $this->translator->trans('notification.browser.new.content', locale: $locale),
            $this->translator->trans('email.security.advice_browser', locale: $locale),
            self::SECURITY_PAGE,
            $user->getEmail(),
            byOwner: true,
        );
    }

    public function deviceLinked(User $user, UserDevice $device): void
    {
        $locale = $user->getLocale();
        // both were typed on the terminal asking to be linked
        $parameters = [
            'name' => self::oneLine($device->getName()),
            'platform' => self::oneLine($device->getPlatform()),
        ];

        $this->alert(
            $user,
            'device_linked',
            $this->translator->trans('notification.device.approved.subject', locale: $locale),
            $this->translator->trans('notification.device.approved.content', $parameters, locale: $locale),
            $this->translator->trans('email.security.advice_device', locale: $locale),
            self::DEVICES_PAGE,
            $user->getEmail(),
            byOwner: true,
        );
    }

    public function totpRemoved(User $user): void
    {
        $locale = $user->getLocale();

        $this->alert(
            $user,
            'totp_removed',
            $this->translator->trans('notification.totp.removed.subject', locale: $locale),
            $this->translator->trans('notification.totp.removed.content', locale: $locale),
            $this->translator->trans('email.security.advice_admin', locale: $locale),
            self::SECURITY_PAGE,
            $user->getEmail(),
            byOwner: false,
        );
    }

    private function alert(
        User $user,
        string $type,
        string $subject,
        string $content,
        string $advice,
        string $path,
        ?string $to,
        bool $byOwner,
        bool $linkInEmail = true,
    ): void {
        // nobody is left to warn about an account nobody can sign in to
        if ($user->isBlocked()) {
            return;
        }

        $context = ['owner_id' => $user->getId(), 'alert' => $type];

        try {
            $this->notifications->notify($user, $subject, $content, NotificationImportance::HIGH, $path, kind: NotificationKind::SECURITY);
        } catch (\Throwable $e) {
            // no exception attached: its message may quote an address
            $this->logger->error('A security alert could not reach the inbox.', $context + ['error_class' => $e::class]);
        }

        if (null === $to || '' === $to) {
            return;
        }

        try {
            $this->mailer->sendSecurityAlert($user, $to, $subject, $content, $this->details($user, $byOwner), $advice, $linkInEmail ? $path : null);
        } catch (\Throwable $e) {
            $this->logger->error('A security alert could not be e-mailed.', $context + ['error_class' => $e::class]);
        }
    }

    /**
     * When, and from where if the owner's own request did it: an administrator's browser and address
     * are none of the owner's business.
     *
     * @return list<string>
     */
    private function details(User $user, bool $byOwner): array
    {
        $locale = $user->getLocale() ?? $this->defaultLocale;
        $timezone = $user->getTimezone() ?? 'UTC';
        $date = (new \IntlDateFormatter($locale, \IntlDateFormatter::LONG, \IntlDateFormatter::SHORT, $timezone))->format($this->clock->now());

        $request = $byOwner ? $this->requests->getMainRequest() : null;
        $origin = null === $request ? null : RequestOrigin::of($request);
        $client = implode(' · ', array_filter([$origin?->browser, $origin?->os]));
        $ip = $origin?->ip;

        return array_values(array_filter([
            $this->translator->trans('email.security.when', ['date' => $date.' ('.$timezone.')'], locale: $locale),
            '' === $client ? null : $this->translator->trans('email.security.client', ['client' => $client], locale: $locale),
            null === $ip ? null : $this->translator->trans('email.security.ip', ['ip' => $ip], locale: $locale),
        ]));
    }

    private static function oneLine(string $value): string
    {
        return trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $value));
    }
}
