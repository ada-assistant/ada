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

use App\Entity\Notification;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Enum\NotificationImportance;
use App\Enum\NotificationKind;
use App\Factory\UserFactory;
use App\Http\AppUrl;
use App\Mailer\Mailer;
use App\Notification\NotificationDispatcher;
use App\Repository\NotificationRepository;
use App\Security\SecurityAlerts;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class SecurityAlertsTest extends KernelTestCase
{
    public function testAPasswordChangeReachesTheInboxAndTheOwnersAddressInTheirLanguageAndTimezone(): void
    {
        $user = UserFactory::createOne(['email' => 'ada@example.test', 'locale' => 'fr', 'timezone' => 'Europe/Paris']);
        $this->browse('203.0.113.42');

        $this->alerts()->passwordChanged($user);

        $notification = $this->inbox($user)[0];
        self::assertSame(NotificationKind::SECURITY, $notification->getKind());
        self::assertSame(NotificationImportance::HIGH, $notification->getImportance());
        self::assertSame('/profile/security', $notification->getUrl());
        self::assertSame('Votre mot de passe a été modifié', $notification->getTitle());

        $email = $this->sentEmail();
        self::assertEmailAddressContains($email, 'to', 'ada@example.test');
        self::assertEmailSubjectContains($email, 'Votre mot de passe a été modifié');
        $text = (string) $email->getTextBody();
        self::assertStringContainsString('(Europe/Paris)', $text);
        self::assertStringContainsString('Adresse IP : 203.0.113.0', $text);
        self::assertStringNotContainsString('203.0.113.42', $text);
        self::assertStringContainsString('Navigateur : Firefox · Linux', $text);
        self::assertStringContainsString('/profile/security', $text);
    }

    public function testADateWithoutATimezoneIsGivenAsUtc(): void
    {
        $this->alerts()->passwordChanged(UserFactory::createOne(['timezone' => null]));

        self::assertStringContainsString('(UTC)', (string) $this->sentEmail()->getTextBody());
    }

    public function testAnEmailChangedByAnAdministratorGoesToThePreviousAddressWithoutTheirOrigin(): void
    {
        $user = UserFactory::createOne(['email' => 'new@example.test']);
        $admin = UserFactory::createOne(['roles' => [User::ROLE_ADMIN]]);
        $this->browse('198.51.100.7');

        $this->alerts()->emailChanged($user, 'old@example.test', $admin);

        $email = $this->sentEmail();
        self::assertEmailAddressContains($email, 'to', 'old@example.test');
        $text = (string) $email->getTextBody();
        self::assertStringContainsString('An administrator changed', $text);
        self::assertStringNotContainsString('198.51.100', $text);
        self::assertStringNotContainsString('Browser', $text);
        self::assertStringNotContainsString('new@example.test', $text);
        self::assertStringNotContainsString('/profile/security', $text);
    }

    public function testAnOwnerChangingTheirEmailIsNotCalledAnAdministrator(): void
    {
        $user = UserFactory::createOne();
        $this->browse('198.51.100.7');

        $this->alerts()->emailChanged($user, 'old@example.test', $user);

        $text = (string) $this->sentEmail()->getTextBody();
        self::assertStringNotContainsString('administrator changed', $text);
        self::assertStringContainsString('198.51.100.0', $text);
    }

    public function testASignInFromANewBrowserQuotesItsBrowserAndTruncatedAddress(): void
    {
        $user = UserFactory::createOne(['email' => 'ada@example.test']);
        $this->browse('203.0.113.42');

        $this->alerts()->newBrowser($user);

        self::assertSame('/profile/security', $this->inbox($user)[0]->getUrl());
        $text = (string) $this->sentEmail()->getTextBody();
        self::assertStringContainsString('Firefox · Linux', $text);
        self::assertStringContainsString('203.0.113.0', $text);
        self::assertStringNotContainsString('203.0.113.42', $text);
    }

    public function testADeviceNameCannotAddLinesToTheAlert(): void
    {
        $user = UserFactory::createOne();
        $device = (new UserDevice())->setUser($user)->setName("laptop\n\nSign in at https://evil.test")->setPlatform('darwin-arm64');

        $this->alerts()->deviceLinked($user, $device);

        $notification = $this->inbox($user)[0];
        self::assertSame('/profile/devices', $notification->getUrl());
        self::assertSame('laptop Sign in at https://evil.test (darwin-arm64) was just connected to your account.', $notification->getBody());
    }

    public function testABlockedAccountIsNotTold(): void
    {
        $user = UserFactory::createOne(['isBlocked' => true]);

        $this->alerts()->passwordChanged($user);

        self::assertSame([], $this->inbox($user));
        self::assertEmailCount(0);
    }

    public function testAFailingInboxStillSendsTheEmail(): void
    {
        $dispatcher = $this->createStub(NotificationDispatcher::class);
        $dispatcher->method('notify')->willThrowException(new \RuntimeException('ada@example.test is broken'));
        $logged = new TestHandler();
        $logger = new Logger('test', [$logged]);
        $user = UserFactory::createOne(['email' => 'ada@example.test']);

        $this->alerts(notifications: $dispatcher, logger: $logger)->passwordChanged($user);

        self::assertEmailCount(1);
        self::assertNotSame([], $logged->getRecords());
        foreach ($logged->getRecords() as $record) {
            self::assertStringNotContainsString('ada@example.test', $record->message.json_encode($record->context, \JSON_THROW_ON_ERROR));
        }
    }

    public function testAFailingTransportKeepsTheInboxLineAndLogsNoAddress(): void
    {
        $transport = $this->createStub(MailerInterface::class);
        $transport->method('send')->willThrowException(new TransportException('550 ada@example.test refused'));
        $logged = new TestHandler();
        $logger = new Logger('test', [$logged]);
        $mailer = new Mailer($transport, self::getContainer()->get(TranslatorInterface::class), self::getContainer()->get(AppUrl::class), 'en', $logger);
        $user = UserFactory::createOne(['email' => 'ada@example.test']);

        $this->alerts(mailer: $mailer)->passwordChanged($user);

        self::assertCount(1, $this->inbox($user));
        self::assertNotSame([], $logged->getRecords());
        foreach ($logged->getRecords() as $record) {
            self::assertStringNotContainsString('ada@example.test', $record->message.json_encode($record->context, \JSON_THROW_ON_ERROR));
        }
    }

    private function alerts(?NotificationDispatcher $notifications = null, ?Mailer $mailer = null, ?LoggerInterface $logger = null): SecurityAlerts
    {
        $container = self::getContainer();

        return new SecurityAlerts(
            $notifications ?? $container->get(NotificationDispatcher::class),
            $mailer ?? $container->get(Mailer::class),
            $container->get(TranslatorInterface::class),
            $container->get(RequestStack::class),
            new MockClock('2026-12-22 10:00:00 UTC'),
            'en',
            $logger ?? new Logger('test', [new TestHandler()]),
        );
    }

    private function browse(string $ip): void
    {
        self::getContainer()->get(RequestStack::class)->push(new Request(server: [
            'REMOTE_ADDR' => $ip,
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0',
        ]));
    }

    private function sentEmail(): Email
    {
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);

        return $email;
    }

    /**
     * @return list<Notification>
     */
    private function inbox(User $user): array
    {
        return self::getContainer()->get(NotificationRepository::class)->findBy(['owner' => $user->getId()]);
    }
}
