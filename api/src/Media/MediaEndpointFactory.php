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

namespace App\Media;

use App\Config\AdaConfig;
use App\Config\InstanceConfigStore;
use App\Enum\MediaKind;
use App\Http\GuardedFetcher;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds the endpoint of one kind of generated media from the "models" entry whose
 * "modalities.output" names it; with none, the endpoint is inert (isConfigured() is false).
 */
final readonly class MediaEndpointFactory
{
    public function __construct(
        private InstanceConfigStore $config,
        private HttpClientInterface $httpClient,
        private GuardedFetcher $fetcher,
    ) {
    }

    public function create(MediaKind $kind): MediaEndpoint
    {
        return $this->build($kind, match ($kind) {
            MediaKind::Image => AdaConfig::OUTPUT_IMAGE,
            MediaKind::Audio => AdaConfig::OUTPUT_AUDIO,
            MediaKind::Video => AdaConfig::OUTPUT_VIDEO,
            MediaKind::File => throw new \LogicException('No model generates a file.'),
        });
    }

    // the model that reads a recording: it makes no file, audio is what it is sent
    public function createTranscription(): MediaEndpoint
    {
        return $this->build(MediaKind::Audio, AdaConfig::OUTPUT_TRANSCRIPTION);
    }

    /**
     * @param AdaConfig::OUTPUT_IMAGE|AdaConfig::OUTPUT_AUDIO|AdaConfig::OUTPUT_VIDEO|AdaConfig::OUTPUT_TRANSCRIPTION $output
     */
    private function build(MediaKind $kind, string $output): MediaEndpoint
    {
        $config = $this->config->current();
        $model = $config->mediaModel($output);
        if (null === $model) {
            return new MediaEndpoint($this->httpClient, $this->fetcher, $kind);
        }

        $platform = $config->platforms()[$model['platform']];

        return new MediaEndpoint(
            $this->httpClient,
            $this->fetcher,
            $kind,
            $platform['base_url'],
            $platform['api_key'],
            $model['model'],
            $model['options'],
            $model['path'],
            $model['quota_cost'],
            $model['quota_multiplier'],
            $model['name'],
        );
    }
}
