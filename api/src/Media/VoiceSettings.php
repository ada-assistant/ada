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
use App\Enum\PrivacyLevel;

/**
 * What the instance offers for the voice: dictation needs a transcription model, reading an answer aloud
 * an audio model declared as a voice ("advanced.voice.read_aloud"). A configuration that cannot be read
 * offers neither.
 */
final readonly class VoiceSettings
{
    public function __construct(private InstanceConfigStore $config)
    {
    }

    public function dictation(): bool
    {
        return null !== $this->model(AdaConfig::OUTPUT_TRANSCRIPTION);
    }

    public function readAloud(): bool
    {
        return ($this->voice()['read_aloud'] ?? false) && null !== $this->model(AdaConfig::OUTPUT_AUDIO);
    }

    // a model nobody vouched for is a third party: the interface says the audio, or the answer, leaves the instance
    public function dictationExternal(): bool
    {
        return $this->dictation() && PrivacyLevel::PRIVATE->value !== $this->model(AdaConfig::OUTPUT_TRANSCRIPTION)['privacy'];
    }

    public function readAloudExternal(): bool
    {
        return $this->readAloud() && PrivacyLevel::PRIVATE->value !== $this->model(AdaConfig::OUTPUT_AUDIO)['privacy'];
    }

    public function maxSeconds(): int
    {
        return $this->voice()['max_seconds'] ?? 120;
    }

    public function maxChars(): int
    {
        return $this->voice()['read_aloud_max_chars'] ?? 4000;
    }

    /**
     * @return array{max_seconds: int, read_aloud: bool, read_aloud_max_chars: int}|null
     */
    private function voice(): ?array
    {
        try {
            return $this->config->current()->voice();
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * @param AdaConfig::OUTPUT_AUDIO|AdaConfig::OUTPUT_TRANSCRIPTION $output
     *
     * @return array{privacy: string}|null
     */
    private function model(string $output): ?array
    {
        try {
            return $this->config->current()->mediaModel($output);
        } catch (\RuntimeException) {
            return null;
        }
    }
}
