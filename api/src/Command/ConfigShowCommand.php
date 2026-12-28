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

namespace App\Command;

use App\Config\ConfigReport;
use App\Config\InstanceConfigStore;
use App\Config\SecretPaths;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'ada:config:show', description: 'Show what the instance is configured with (edited in the administration), secrets left out')]
final readonly class ConfigShowCommand
{
    public function __construct(
        private InstanceConfigStore $store,
        private ConfigReport $report,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Print the stored document as JSON, without its secrets')] bool $json = false,
    ): int {
        if ($json) {
            $masked = SecretPaths::mask($this->store->current()->toArray());
            $io->writeln(json_encode(['revision' => $this->store->revision(), 'document' => (object) $masked['document'], 'secrets_set' => $masked['secrets']], \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));

            return Command::SUCCESS;
        }

        $report = $this->report->build();
        if (null !== $report['error']) {
            $io->error($report['error']);

            return Command::FAILURE;
        }

        $io->title(\sprintf('Instance configuration, revision %d', $this->store->revision()));

        if ([] !== $report['tiers']) {
            $io->table(['Tier', 'Provider', 'Model', 'Privacy', 'Default'], array_map(
                static fn (array $tier): array => [$tier['name'], $tier['platform'], $tier['model'], $tier['privacy'], $tier['is_default'] ? '✓' : '—'],
                $report['tiers'],
            ));
        }

        $io->definitionList(
            ['Memory model' => $report['memory_model'] ?? '—'],
            ['Image generation' => $report['media']['image'] ?? '—'],
            ['Audio generation' => $report['media']['audio'] ?? '—'],
            ['Video generation' => $report['media']['video'] ?? '—'],
            ['Transcription' => $report['media']['transcription'] ?? '—'],
            ['Single sign-on' => implode(', ', $report['sso']) ?: '—'],
            ['Messaging apps' => implode(', ', $report['channels']) ?: '—'],
            ['Web search' => $report['web_search'] ? '✓' : '—'],
        );

        foreach ($report['warnings'] as $warning) {
            $io->warning($warning);
        }

        return Command::SUCCESS;
    }
}
