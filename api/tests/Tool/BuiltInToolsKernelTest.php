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

namespace App\Tests\Tool;

use App\Tool\News\GoogleNewsTool;
use App\Tool\Support\SetupAwareToolRegistry;
use App\Tool\Support\ToolMetadataRegistry;
use App\Tool\Weather\WeatherTool;
use App\Tool\Web\WebSearchTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class BuiltInToolsKernelTest extends KernelTestCase
{
    public function testWebSearchIsWithheldUntilItsApiKeyIsSet(): void
    {
        self::bootKernel();
        $registry = self::getContainer()->get(SetupAwareToolRegistry::class);
        self::assertInstanceOf(SetupAwareToolRegistry::class, $registry);

        // config.test.json carries no web_search.api_key
        self::assertFalse($registry->isClassAllowed(WebSearchTool::class));
        self::assertTrue($registry->isClassAllowed(WeatherTool::class));
        self::assertTrue($registry->isClassAllowed(GoogleNewsTool::class));
    }

    public function testWeatherAndNewsDeclareTheirActivityInBothLanguages(): void
    {
        self::bootKernel();
        $registry = self::getContainer()->get(ToolMetadataRegistry::class);
        self::assertInstanceOf(ToolMetadataRegistry::class, $registry);
        $translator = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorInterface::class, $translator);

        self::assertSame('lucide:cloud-sun', $registry->forTool('weather_forecast')->icon);

        foreach (['weather_forecast', 'news_headlines', 'news_search', 'web_search'] as $tool) {
            $label = $registry->forTool($tool)->label;
            foreach (['en', 'fr'] as $locale) {
                self::assertNotSame($label, $translator->trans($label, [], null, $locale), \sprintf('"%s" has no %s translation.', $label, $locale));
            }
        }
    }
}
