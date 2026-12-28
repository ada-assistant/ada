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

namespace App\Tests\Media;

use App\Media\VoiceSettings;
use App\Tests\Double\StaticConfigStore;
use PHPUnit\Framework\TestCase;

final class VoiceSettingsTest extends TestCase
{
    private const array MODELS = [
        'chat' => ['platform' => 'p', 'model' => 'c'],
        'whisper' => ['platform' => 'p', 'model' => 'whisper-1', 'modalities' => ['input' => ['audio']], 'privacy' => 'private'],
        'tts' => ['platform' => 'p', 'model' => 'tts', 'modalities' => ['output' => ['audio']]],
    ];

    /**
     * @param array<string, mixed> $document
     */
    private function settings(array $document): VoiceSettings
    {
        return new VoiceSettings(new StaticConfigStore(['platforms' => ['p' => ['base_url' => 'https://x']]] + $document));
    }

    public function testAnInstanceWithoutVoiceModelsOffersNothing(): void
    {
        $settings = $this->settings(['models' => ['chat' => self::MODELS['chat']]]);

        self::assertFalse($settings->dictation());
        self::assertFalse($settings->dictationExternal());
        self::assertFalse($settings->readAloud());
        self::assertFalse($settings->readAloudExternal());
        self::assertSame(120, $settings->maxSeconds());
        self::assertSame(4000, $settings->maxChars());
    }

    public function testATranscriptionModelOffersDictation(): void
    {
        $settings = $this->settings(['models' => self::MODELS, 'advanced' => ['voice' => ['max_seconds' => 45]]]);

        self::assertTrue($settings->dictation());
        // declared private: the recording stays with the operator
        self::assertFalse($settings->dictationExternal());
        self::assertSame(45, $settings->maxSeconds());
    }

    public function testAnAudioModelReadsAloudOnlyWhenDeclaredAVoice(): void
    {
        // it may be a music model
        self::assertFalse($this->settings(['models' => self::MODELS])->readAloud());

        $settings = $this->settings(['models' => self::MODELS, 'advanced' => ['voice' => ['read_aloud' => true, 'read_aloud_max_chars' => 900]]]);
        self::assertTrue($settings->readAloud());
        // no privacy declared: a third party
        self::assertTrue($settings->readAloudExternal());
        self::assertSame(900, $settings->maxChars());
    }

    public function testAConfigurationThatCannotBeReadOffersNothing(): void
    {
        $settings = $this->settings(['models' => self::MODELS, 'advanced' => ['voice' => ['max_seconds' => 'long']]]);

        self::assertFalse($settings->readAloud());
        self::assertSame(120, $settings->maxSeconds());
    }
}
