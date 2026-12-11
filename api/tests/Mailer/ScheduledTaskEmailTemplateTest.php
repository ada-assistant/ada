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

final class ScheduledTaskEmailTemplateTest extends KernelTestCase
{
    /** @return array{string, string} */
    private function render(string $locale, ?string $body): array
    {
        self::bootKernel();
        $container = self::getContainer();
        $context = ['title' => 'Briefing <done>', 'body' => $body, 'url' => 'https://ada.test/chat/abc', 'locale' => $locale];

        return $container->get(LocaleSwitcher::class)->runWithLocale($locale, static fn (): array => [
            $container->get(Environment::class)->render('email/scheduled_task.html.twig', $context),
            $container->get(Environment::class)->render('email/scheduled_task.txt.twig', $context),
        ]);
    }

    public function testItRendersTheOutcomeAndTheLinkInTheOwnersLocale(): void
    {
        [$html, $text] = $this->render('fr', 'Terminée.');

        self::assertStringContainsString('lang="fr"', $html);
        self::assertStringContainsString('Ouvrir la conversation', $html);
        self::assertStringContainsString('href="https://ada.test/chat/abc"', $html);
        self::assertStringContainsString('Terminée.', $html);
        self::assertStringContainsString('Ouvrir la conversation: https://ada.test/chat/abc', $text);
    }

    public function testItEscapesTheTitleInHtmlAndOmitsAMissingBody(): void
    {
        [$html, $text] = $this->render('en', null);

        self::assertStringContainsString('Briefing &lt;done&gt;', $html);
        self::assertStringNotContainsString('<done>', $html);
        self::assertStringContainsString('Open the conversation', $text);
    }
}
