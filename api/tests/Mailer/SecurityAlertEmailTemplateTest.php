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

namespace App\Tests\Mailer;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

final class SecurityAlertEmailTemplateTest extends KernelTestCase
{
    /** @return array{string, string} */
    private function render(string $locale, ?string $url): array
    {
        self::bootKernel();
        $container = self::getContainer();
        $context = [
            'title' => 'Alert',
            'body' => '<img src=x onerror=alert(1)> was just connected.',
            'details' => ['Browser: <script>'],
            'advice' => 'Do nothing.',
            'url' => $url,
            'locale' => $locale,
        ];

        return $container->get(LocaleSwitcher::class)->runWithLocale($locale, static fn (): array => [
            $container->get(Environment::class)->render('email/security_alert.html.twig', $context),
            $container->get(Environment::class)->render('email/security_alert.txt.twig', $context),
        ]);
    }

    public function testItEscapesWhatOthersTypedAndLinksToThePage(): void
    {
        [$html, $text] = $this->render('fr', 'https://ada.test/profile/security');

        self::assertStringContainsString('lang="fr"', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('href="https://ada.test/profile/security"', $html);
        self::assertStringContainsString('Vérifier mon compte: https://ada.test/profile/security', $text);
    }

    public function testWithoutAPageThereIsNoLink(): void
    {
        [$html, $text] = $this->render('en', null);

        self::assertStringNotContainsString('<a ', $html);
        self::assertStringNotContainsString('Check my account', $text);
    }
}
