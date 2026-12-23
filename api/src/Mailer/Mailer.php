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

namespace App\Mailer;

use App\Entity\User;
use App\Http\AppUrl;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;

final readonly class Mailer
{
    public function __construct(
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private AppUrl $appUrl,
        #[Autowire('%kernel.default_locale%')]
        private string $defaultLocale,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function sendPasswordReset(User $user, ResetPasswordToken $resetToken): void
    {
        $locale = $user->getLocale();

        $email = (new TemplatedEmail())
            ->to((string) $user->getEmail())
            // the body goes through LocaleSwitcher, the subject does not — hence both
            ->locale($locale)
            ->subject($this->translator->trans('email.password_reset.subject', locale: $locale))
            ->htmlTemplate('reset_password/email.html.twig')
            ->context([
                'resetToken' => $resetToken,
                'resetUrl' => $this->appUrl->absolute('/reset-password/reset/'.$resetToken->getToken()),
                'locale' => $locale ?? $this->defaultLocale,
            ]);

        $this->deliver($email, 'password_reset', $user);
    }

    public function sendWelcome(User $user, ResetPasswordToken $resetToken): void
    {
        $locale = $user->getLocale();

        $email = (new TemplatedEmail())
            ->to((string) $user->getEmail())
            ->locale($locale)
            ->subject($this->translator->trans('email.welcome.subject', locale: $locale))
            ->htmlTemplate('email/welcome.html.twig')
            ->context([
                'user' => $user,
                'resetToken' => $resetToken,
                'resetUrl' => $this->appUrl->absolute('/reset-password/reset/'.$resetToken->getToken()),
                'locale' => $locale ?? $this->defaultLocale,
            ]);

        $this->deliver($email, 'welcome', $user);
    }

    /**
     * The scheduled-task outcome is a courtesy copy of a notification: a transport failure is logged
     * as a warning and reported as false, never thrown into the task's run.
     */
    public function sendScheduledTask(User $user, string $subject, ?string $body, string $url): bool
    {
        $locale = $user->getLocale();

        $email = (new TemplatedEmail())
            ->to((string) $user->getEmail())
            ->locale($locale)
            ->subject($subject)
            ->htmlTemplate('email/scheduled_task.html.twig')
            ->textTemplate('email/scheduled_task.txt.twig')
            ->context([
                'title' => $subject,
                'body' => $body,
                'url' => $url,
                'locale' => $locale ?? $this->defaultLocale,
            ]);

        try {
            $this->mailer->send($email);
        } catch (TransportExceptionInterface $e) {
            // the exception is not attached: its message may quote the recipient
            $this->logger?->warning('A scheduled task e-mail could not be sent.', ['owner_id' => $user->getId(), 'error_class' => $e::class]);

            return false;
        }

        $this->logger?->info('An e-mail was handed to the transport.', ['kind' => 'scheduled_task', 'owner_id' => $user->getId()]);

        return true;
    }

    /**
     * The address is given apart from the account: after a change of e-mail it is the previous one.
     * A transport failure is logged without the exception (it may quote the recipient), never thrown.
     *
     * @param list<string> $details
     * @param string|null  $path    a path inside the SPA; null sends no link
     */
    public function sendSecurityAlert(User $user, string $to, string $subject, string $body, array $details, string $advice, ?string $path): void
    {
        $locale = $user->getLocale();

        $email = (new TemplatedEmail())
            ->to($to)
            ->locale($locale)
            ->subject($subject)
            ->htmlTemplate('email/security_alert.html.twig')
            ->textTemplate('email/security_alert.txt.twig')
            ->context([
                'title' => $subject,
                'body' => $body,
                'details' => $details,
                'advice' => $advice,
                'url' => null === $path ? null : $this->appUrl->absolute($path),
                'locale' => $locale ?? $this->defaultLocale,
            ]);

        try {
            $this->mailer->send($email);
        } catch (TransportExceptionInterface $e) {
            $this->logger?->warning('A security alert could not be e-mailed.', ['owner_id' => $user->getId(), 'error_class' => $e::class]);

            return;
        }

        $this->logger?->info('An e-mail was handed to the transport.', ['kind' => 'security_alert', 'owner_id' => $user->getId()]);
    }

    // the kind and the owner only exist here: the transport error alone does not say which mail failed
    private function deliver(Email $email, string $kind, User $user): void
    {
        try {
            $this->mailer->send($email);
        } catch (TransportExceptionInterface $e) {
            $this->logger?->error('An e-mail could not be sent.', ['kind' => $kind, 'owner_id' => $user->getId(), 'exception' => $e]);

            throw $e;
        }

        $this->logger?->info('An e-mail was handed to the transport.', ['kind' => $kind, 'owner_id' => $user->getId()]);
    }
}
