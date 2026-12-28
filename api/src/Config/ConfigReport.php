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

namespace App\Config;

use App\Channel\ChannelAdapterInterface;
use App\Tool\Support\ToolMetadataRegistry;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * What the stored configuration amounts to, in a form a person can check: which model answers on
 * each tier, what runs the memory, what is switched on. No secret appears in it.
 */
final readonly class ConfigReport
{
    /**
     * @param iterable<ChannelAdapterInterface> $channelAdapters
     */
    public function __construct(
        private InstanceConfigStore $store,
        #[AutowireIterator('app.channel_adapter')]
        private iterable $channelAdapters = [],
        private ?ToolMetadataRegistry $tools = null,
    ) {
    }

    /**
     * @return array{
     *     error: string|null,
     *     tiers: list<array{name: string, label: string, platform: string, model: string, privacy: string, is_default: bool}>,
     *     memory_model: string|null,
     *     media: array{image: string|null, audio: string|null, video: string|null, transcription: string|null},
     *     sso: list<string>,
     *     channels: list<string>,
     *     web_search: bool,
     *     warnings: list<string>,
     *     known_channels: list<string>,
     *     known_tools: list<string>,
     * }
     */
    public function build(): array
    {
        $report = ['error' => null, 'tiers' => [], 'memory_model' => null, 'media' => ['image' => null, 'audio' => null, 'video' => null, 'transcription' => null], 'sso' => [], 'channels' => [], 'web_search' => false, 'warnings' => [], 'known_channels' => [], 'known_tools' => $this->tools?->names() ?? []];

        foreach ($this->channelAdapters as $adapter) {
            $report['known_channels'][] = $adapter->name();
        }

        try {
            $config = $this->store->current();
            $config->validate();
        } catch (\RuntimeException $e) {
            // a document saved by an earlier version that this one refuses: said plainly, the rest stays empty
            return ['error' => $e->getMessage()] + $report;
        }

        foreach ($config->agentTiers() as $name => $tier) {
            $report['tiers'][] = ['name' => $name, 'label' => $tier['label'], 'platform' => $tier['platform'], 'model' => $tier['model'], 'privacy' => $tier['privacy'], 'is_default' => $tier['is_default']];
        }
        if ([] === $report['tiers']) {
            $report['warnings'][] = 'No tier is configured: the assistant has no model to chat with.';
        }

        $report['memory_model'] = $config->memoryModel()['model'] ?? null;
        foreach (array_keys($report['media']) as $output) {
            $report['media'][$output] = $config->mediaModel($output)['model'] ?? null;
        }
        $report['sso'] = array_keys($config->ssoProviders());
        $report['channels'] = array_keys($config->channels());
        $report['web_search'] = '' !== $config->webSearchApiKey();

        foreach (array_diff($report['channels'], $report['known_channels']) as $unknown) {
            $report['warnings'][] = \sprintf('"%s" names no messaging app this version knows: nothing will listen to it.', $unknown);
        }

        return $report;
    }
}
