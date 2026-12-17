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

use App\Channel\ChannelAdapterInterface;
use App\Config\AdaConfig;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Filesystem\Path;

#[AsCommand(
    name: 'ada:config:validate',
    description: 'Validate a config.json (the active one by default) without applying it',
)]
final readonly class ConfigValidateCommand
{
    /**
     * @param iterable<ChannelAdapterInterface> $channelAdapters
     */
    public function __construct(
        #[Autowire('%ada.config_file%')]
        private string $configFile,
        #[AutowireIterator('app.channel_adapter')]
        private iterable $channelAdapters = [],
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Config file to validate (defaults to the active config.json)')] ?string $path = null,
    ): int {
        $file = null === $path || '' === $path ? $this->configFile : Path::makeAbsolute($path, (string) getcwd());

        // fromFile() reads a missing file as "all defaults", which would be a false success here
        if (!is_file($file)) {
            $io->error(\sprintf('Config file "%s" does not exist.', $file));

            return Command::FAILURE;
        }

        try {
            $config = AdaConfig::fromFile($file);
            $config->platforms();
            $models = $config->models();
            $tiers = $config->agentTiers();
            $utility = $config->utilityModel();
            $ssoProviders = $config->ssoProviders();
            $channels = array_keys($config->channels());
            $webSearch = '' !== $config->webSearchApiKey();
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->title(\sprintf('Config %s', $file));

        if ([] === $tiers) {
            $io->warning('No agent tier is declared under "agents": the assistant has no model to chat with.');
        } else {
            $rows = [];
            foreach ($tiers as $name => $tier) {
                $rows[] = [$name, $tier['platform'], $tier['model'], $tier['privacy'], $tier['is_default'] ? '✓' : '—'];
            }
            $io->table(['Tier', 'Platform', 'Model', 'Privacy', 'Default'], $rows);
        }

        $summary = [
            ['Models' => (string) \count($models)],
            ['Utility model' => $utility['model'] ?? '—'],
        ];
        foreach ([AdaConfig::OUTPUT_IMAGE, AdaConfig::OUTPUT_AUDIO, AdaConfig::OUTPUT_VIDEO] as $output) {
            $summary[] = [ucfirst($output).' generation' => $config->mediaModel($output)['model'] ?? '—'];
        }
        $summary[] = ['Single sign-on' => [] !== $ssoProviders ? implode(', ', array_keys($ssoProviders)) : '—'];
        $knownChannels = [];
        foreach ($this->channelAdapters as $adapter) {
            $knownChannels[] = $adapter->name();
        }
        foreach (array_diff($channels, $knownChannels) as $unknown) {
            $io->warning(\sprintf('"channels.%s" names no messaging app this version knows: nothing will listen to it.', $unknown));
        }
        $summary[] = ['Messaging apps' => [] !== $channels ? implode(', ', $channels) : '—'];
        $summary[] = ['Web search' => $webSearch ? '✓' : '—'];

        $io->definitionList(...$summary);

        $io->success('The configuration is valid.');
        $io->note('Run bin/console cache:clear to apply it.');

        return Command::SUCCESS;
    }
}
