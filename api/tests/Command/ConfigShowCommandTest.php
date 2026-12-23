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

namespace App\Tests\Command;

use App\Command\ConfigShowCommand;
use App\Config\ConfigReport;
use App\Tests\Double\StaticConfigStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

final class ConfigShowCommandTest extends TestCase
{
    private const array DOCUMENT = [
        'platforms' => ['mistral' => ['base_url' => 'https://api.mistral.ai', 'api_key' => 'sk-very-secret']],
        'models' => ['small' => ['platform' => 'mistral', 'model' => 'mistral-small-latest']],
        'agents' => ['fast' => ['model' => 'small', 'label' => 'Fast']],
        'web_search' => ['api_key' => 'tvly-secret'],
        'channels' => ['carrier-pigeon' => ['privacy' => 'public']],
    ];

    public function testItSummarisesTheConfigurationWithoutASecret(): void
    {
        [$code, $output] = $this->show(self::DOCUMENT);

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('mistral-small-latest', $output);
        self::assertStringContainsString('carrier-pigeon', $output);
        self::assertStringContainsString('names no messaging app', $output);
        self::assertStringNotContainsString('sk-very-secret', $output);
    }

    public function testTheJsonFormLeavesTheSecretsOutAndNamesThoseThatAreSet(): void
    {
        [$code, $output] = $this->show(self::DOCUMENT, json: true);

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringNotContainsString('sk-very-secret', $output);
        self::assertStringNotContainsString('tvly-secret', $output);
        $decoded = json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['web_search.api_key', 'platforms.mistral.api_key'], $decoded['secrets_set']);
        self::assertSame('https://api.mistral.ai', $decoded['document']['platforms']['mistral']['base_url']);
    }

    public function testAnInstanceNeverConfiguredSaysSo(): void
    {
        [$code, $output] = $this->show([]);

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('No tier is configured', $output);
    }

    public function testAStoredDocumentThisVersionRefusesIsAnError(): void
    {
        [$code, $output] = $this->show(['models' => ['small' => ['platform' => 'nowhere', 'model' => 'x']]]);

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('nowhere', $output);
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array{int, string}
     */
    private function show(array $document, bool $json = false): array
    {
        $store = new StaticConfigStore($document);
        $output = new BufferedOutput();
        $code = (new ConfigShowCommand($store, new ConfigReport($store)))(new SymfonyStyle(new ArrayInput([]), $output), $json);

        return [$code, $output->fetch()];
    }
}
