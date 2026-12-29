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

namespace App\Tests\Config;

use App\Config\AdaConfig;
use App\Config\InvalidConfigException;
use App\Enum\ProviderType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for AdaConfig — the single reader/validator of the instance configuration.
 */
final class AdaConfigTest extends TestCase
{
    private function config(string $json): AdaConfig
    {
        return AdaConfig::fromJson($json);
    }

    // ──────────────────────────────────────────────────────────────
    //  agentTiers
    // ──────────────────────────────────────────────────────────────

    private const MODELS_SECTION = '
        "platforms": {"openai": {"base_url": "https://api.openai.com/v1"}, "mistral": {"base_url": "https://api.mistral.ai/v1"}},
        "models": {
            "gpt": {"platform": "openai", "model": "gpt-4o"},
            "large": {"platform": "mistral", "model": "mistral-large-latest", "options": {"temperature": 0.3}}
        }';

    public function testAMisspeltRootKeyIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unknown key "agent"');

        $this->config('{"agent": {}}');
    }

    public function testAMisspeltAdvancedKeyIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unknown key "advanced.max_tool_call"');

        $this->config('{"advanced": {"max_tool_call": 5}}');
    }

    public function testEveryDocumentedAdvancedKeyIsAccepted(): void
    {
        $config = $this->config('{"advanced": {"max_tool_calls": 4, "max_output_tokens": 1, "http_timeout": 1, "streaming_flush_interval": 0.1, "context_budget_tokens": 1, "context_keep_tool_results": 1, "memory": {}, "subagent": {}, "device": {}, "attachments": {}, "artifacts": {}}}');

        self::assertSame('4', $config->toEnvVars()['ADA_MAX_TOOL_CALLS']);
    }

    public function testAgentTiersResolvesModelReferences(): void
    {
        $config = $this->config('{'.self::MODELS_SECTION.',
            "agents": {"fast": {"model": "gpt"}, "medium": {"model": "large"}}
        }');

        self::assertSame([
            'fast' => ['model_ref' => 'gpt', 'platform' => 'openai', 'model' => 'gpt-4o', 'options' => [], 'reasoning' => null, 'privacy' => 'public', 'label' => 'fast', 'description' => '', 'quota_multiplier' => 1.0, 'is_default' => true, 'surfaces' => ['web', 'cli'], 'inline_memory' => true, 'vision' => false, 'context_budget_tokens' => null, 'static_tools' => false, 'compact_prompt' => false, 'exclude_tools' => []],
            'medium' => ['model_ref' => 'large', 'platform' => 'mistral', 'model' => 'mistral-large-latest', 'options' => ['temperature' => 0.3], 'reasoning' => null, 'privacy' => 'public', 'label' => 'medium', 'description' => '', 'quota_multiplier' => 1.0, 'is_default' => false, 'surfaces' => ['web', 'cli'], 'inline_memory' => true, 'vision' => false, 'context_budget_tokens' => null, 'static_tools' => false, 'compact_prompt' => false, 'exclude_tools' => []],
        ], $config->agentTiers());
    }

    public function testAgentTiersAcceptsArbitraryTierNames(): void
    {
        $config = $this->config('{'.self::MODELS_SECTION.',
            "agents": {"rapide": {"model": "gpt"}, "raisonnement": {"model": "large"}}
        }');

        self::assertSame(['rapide', 'raisonnement'], array_keys($config->agentTiers()));
    }

    public function testAgentTiersPreservesDeclarationOrder(): void
    {
        $config = $this->config('{'.self::MODELS_SECTION.',
            "agents": {"z": {"model": "gpt"}, "a": {"model": "large"}, "m": {"model": "gpt"}}
        }');

        self::assertSame(['z', 'a', 'm'], array_keys($config->agentTiers()));
    }

    public function testAgentTiersThrowsWhenModelIsMissing(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is missing a "model"');

        $this->config('{"agents": {"x": {}}}')->agentTiers();
    }

    public function testAgentTiersReturnsEmptyWhenNoAgentsSection(): void
    {
        self::assertSame([], $this->config('{}')->agentTiers());
    }

    public function testAgentTiersThrowsOnUnknownModelReference(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unknown model "acme"');

        $this->config('{"agents": {"fast": {"model": "acme"}}}')->agentTiers();
    }

    public function testAgentTiersThrowsOnTheLegacyStringFormat(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('shorthand is gone');

        $this->config('{"agents": {"fast": "small"}}')->agentTiers();
    }

    public function testAgentTiersThrowsOnNonObjectEntry(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must be a JSON object');

        $this->config('{"agents": {"fast": 42}}')->agentTiers();
    }

    public function testAgentTiersThrowsOnInvalidTierName(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid agent tier name');

        $this->config('{'.self::MODELS_SECTION.', "agents": {"Bad_Name": {"model": "gpt"}}}')->agentTiers();
    }

    public function testAgentTierSurfacesDefaultToBoth(): void
    {
        $config = $this->config('{'.self::MODELS_SECTION.', "agents": {"fast": {"model": "gpt"}}}');

        self::assertSame(['web', 'cli'], $config->agentTiers()['fast']['surfaces']);
    }

    public function testAgentTierSurfacesAreReadPerTier(): void
    {
        $config = $this->config('{'.self::MODELS_SECTION.', "agents": {"fast": {"model": "gpt", "surfaces": ["web"]}, "big": {"model": "large", "surfaces": ["cli", "web"]}, "local": {"model": "gpt", "surfaces": ["cli"]}}}');

        self::assertSame(['web'], $config->agentTiers()['fast']['surfaces']);
        self::assertSame(['cli', 'web'], $config->agentTiers()['big']['surfaces']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidSurfaces(): iterable
    {
        yield 'a string' => ['"web"'];
        yield 'empty' => ['[]'];
        yield 'unknown' => ['["mobile"]'];
        yield 'duplicate' => ['["web", "web"]'];
        yield 'not a string' => ['[1]'];
        yield 'an object' => ['{"a": "web"}'];
    }

    #[DataProvider('invalidSurfaces')]
    public function testAgentTierSurfacesAreValidated(string $surfaces): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('agent tier "fast" key "surfaces"');

        $this->config('{'.self::MODELS_SECTION.', "agents": {"fast": {"model": "gpt", "surfaces": '.$surfaces.'}, "other": {"model": "gpt"}}}')->agentTiers();
    }

    public function testAgentTiersRefuseASurfaceNoTierServes(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no agent tier is available on "cli"');

        $this->config('{'.self::MODELS_SECTION.', "agents": {"fast": {"model": "gpt", "surfaces": ["web"]}}}')->agentTiers();
    }

    public function testAgentTiersDefaultsLabelToTheTierName(): void
    {
        $config = $this->config('{'.self::MODELS_SECTION.', "agents": {"rapide": {"model": "gpt"}}}');

        self::assertSame('rapide', $config->agentTiers()['rapide']['label']);
    }

    public function testAgentTiersDefaultsQuotaMultiplierToOne(): void
    {
        $config = $this->config('{'.self::MODELS_SECTION.', "agents": {"fast": {"model": "gpt"}}}');

        self::assertSame(1.0, $config->agentTiers()['fast']['quota_multiplier']);
    }

    public function testAgentTiersThrowsOnNonNumericQuotaMultiplier(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"quota_multiplier" must be a number');

        $this->config('{'.self::MODELS_SECTION.', "agents": {"fast": {"model": "gpt", "quota_multiplier": "high"}}}')->agentTiers();
    }

    public function testAgentTiersAcceptsAZeroQuotaMultiplier(): void
    {
        $config = $this->config('{'.self::MODELS_SECTION.', "agents": {"local": {"model": "gpt", "quota_multiplier": 0}}}');

        self::assertSame(0.0, $config->agentTiers()['local']['quota_multiplier']);
    }

    public function testAgentTiersThrowsOnNegativeQuotaMultiplier(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"quota_multiplier" must not be negative');

        $this->config('{'.self::MODELS_SECTION.', "agents": {"fast": {"model": "gpt", "quota_multiplier": -1}}}')->agentTiers();
    }

    public function testAgentTiersMarksTheFirstTierDefaultWhenNoneIsFlagged(): void
    {
        $config = $this->config('{'.self::MODELS_SECTION.', "agents": {"z": {"model": "gpt"}, "a": {"model": "large"}}}');
        $tiers = $config->agentTiers();

        self::assertTrue($tiers['z']['is_default']);
        self::assertFalse($tiers['a']['is_default']);
    }

    public function testAgentTiersHonoursAnExplicitDefaultFlag(): void
    {
        $config = $this->config('{'.self::MODELS_SECTION.', "agents": {"z": {"model": "gpt"}, "a": {"model": "large", "default": true}}}');
        $tiers = $config->agentTiers();

        self::assertFalse($tiers['z']['is_default']);
        self::assertTrue($tiers['a']['is_default']);
    }

    public function testAgentTiersThrowsWhenTwoTiersAreDefault(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('are both marked "default": true');

        $this->config('{'.self::MODELS_SECTION.', "agents": {"z": {"model": "gpt", "default": true}, "a": {"model": "large", "default": true}}}')->agentTiers();
    }

    public function testAgentTiersThrowsOnTheRemovedInternalFlag(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('carries the removed "internal" flag');

        $this->config('{'.self::MODELS_SECTION.', "agents": {"a": {"model": "gpt", "internal": true}}}')->agentTiers();
    }

    public function testAgentTiersAlsoThrowsOnAnInternalFlagSetToFalse(): void
    {
        // a leftover "internal": false is just as stale; ignoring it would suggest the key still works
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('carries the removed "internal" flag');

        $this->config('{'.self::MODELS_SECTION.', "agents": {"a": {"model": "gpt", "internal": false}}}')->agentTiers();
    }

    public function testAgentTiersThrowsOnANonBooleanDefaultFlag(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('key "default" must be a boolean');

        $this->config('{'.self::MODELS_SECTION.', "agents": {"a": {"model": "gpt", "default": "yes"}}}')->agentTiers();
    }

    // ──────────────────────────────────────────────────────────────
    //  models
    // ──────────────────────────────────────────────────────────────

    public function testModelsParsesPlatformModelAndOptions(): void
    {
        $config = $this->config('{
            "platforms": {"scaleway": {"base_url": "https://api.scaleway.ai/v1"}},
            "models": {"thinker": {"platform": "scaleway", "model": "glm-5.2", "options": {"reasoning_effort": "high", "temperature": 0.3}}}
        }');

        self::assertSame([
            'thinker' => [
                'name' => 'thinker',
                'price' => null,
                'platform' => 'scaleway',
                'model' => 'glm-5.2',
                'options' => ['reasoning_effort' => 'high', 'temperature' => 0.3],
                'reasoning' => null,
                'privacy' => 'public',
                'inline_memory' => true,
                'static_tools' => false,
                'compact_prompt' => false,
                'exclude_tools' => [],
                'output' => 'text',
                'path' => null,
                'vision' => false,
                'quota_cost' => 0,
                'quota_multiplier' => 1.0,
                'context_budget_tokens' => null,
            ],
        ], $config->models());
    }

    public function testAMediaModelDeclaresWhatAGenerationBillsTheQuota(): void
    {
        $models = $this->config('{
            "platforms": {"p": {"base_url": "https://gen.example"}},
            "models": {
                "flux": {"platform": "p", "model": "flux", "modalities": {"output": ["image"]}, "quota_cost": 2000, "quota_multiplier": 1.5},
                "tts": {"platform": "p", "model": "tts", "modalities": {"output": ["audio"]}}
            }
        }')->models();

        self::assertSame(2000, $models['flux']['quota_cost']);
        self::assertSame(1.5, $models['flux']['quota_multiplier']);
        self::assertSame(0, $models['tts']['quota_cost']);
        self::assertSame(1.0, $models['tts']['quota_multiplier']);
    }

    #[DataProvider('invalidMediaQuota')]
    public function testAnInvalidMediaQuotaIsRefused(string $entry, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->config('{"platforms": {"p": {"base_url": "https://gen.example"}}, "models": {"m": {"platform": "p", "model": "m", '.$entry.'}}}')->models();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidMediaQuota(): iterable
    {
        $image = '"modalities": {"output": ["image"]}, ';

        yield 'cost on a text model' => ['"quota_cost": 10', 'only applies to a model with a non-text'];
        yield 'multiplier on a text model' => ['"quota_multiplier": 2', 'only applies to a model with a non-text'];
        yield 'negative cost' => [$image.'"quota_cost": -1', 'key "quota_cost" must be a whole number'];
        yield 'fractional cost' => [$image.'"quota_cost": 1.5', 'key "quota_cost" must be a whole number'];
        yield 'textual cost' => [$image.'"quota_cost": "10"', 'key "quota_cost" must be a whole number'];
        yield 'negative multiplier' => [$image.'"quota_multiplier": -1', 'key "quota_multiplier" must be a number'];
        yield 'textual multiplier' => [$image.'"quota_multiplier": "2"', 'key "quota_multiplier" must be a number'];
    }

    private const IMAGE_MODELS_SECTION = '
        "platforms": {"pollinations": {"base_url": "https://gen.pollinations.ai"}},
        "models": {
            "flux": {"platform": "pollinations", "model": "flux.2-pro", "modalities": {"output": ["image"]}, "options": {"size": "1024x1024"}},
            "chat": {"platform": "pollinations", "model": "openai"}
        }';

    public function testModelsDefaultOutputToText(): void
    {
        $models = $this->config('{'.self::IMAGE_MODELS_SECTION.'}')->models();

        self::assertSame('text', $models['chat']['output']);
        self::assertSame('image', $models['flux']['output']);
    }

    public function testModelsThrowsOnAnUnknownOutput(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('key "modalities.output" must be a non-empty list of distinct values among "text", "image", "audio", "video"');

        $this->config('{"platforms": {"p": {"base_url": "https://x"}}, "models": {"m": {"platform": "p", "model": "x", "modalities": {"output": ["music"]}}}}')->models();
    }

    public function testAnImageModelCannotDeclareReasoning(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('declare "reasoning"');

        $this->config('{"platforms": {"p": {"base_url": "https://x"}}, "models": {"m": {"platform": "p", "model": "x", "modalities": {"output": ["image"]}, "reasoning": {"a": {}}}}}')->models();
    }

    public function testAnAgentTierCannotUseAnImageModel(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('needs a text model');

        $this->config('{'.self::IMAGE_MODELS_SECTION.', "agents": {"draw": {"model": "flux"}}}')->agentTiers();
    }

    public function testImageModelIsTheOneFlaggedModel(): void
    {
        $config = $this->config('{'.self::IMAGE_MODELS_SECTION.'}');

        $model = $config->mediaModel(AdaConfig::OUTPUT_IMAGE);
        self::assertNotNull($model);
        self::assertNull($model['path']);
        self::assertSame('flux.2-pro', $model['model']);
        self::assertSame(['size' => '1024x1024'], $model['options']);
    }

    public function testImageModelIsNullWithoutAnImageModel(): void
    {
        self::assertNull($this->config('{"platforms": {"p": {"base_url": "https://x"}}, "models": {"m": {"platform": "p", "model": "x"}}}')->mediaModel(AdaConfig::OUTPUT_IMAGE));
    }

    public function testAudioAndVideoModelsAreFoundByTheirOutput(): void
    {
        $config = $this->config('{"platforms": {"p": {"base_url": "https://x"}}, "models": {"a": {"platform": "p", "model": "tts", "modalities": {"output": ["audio"]}, "options": {"voice": "nova"}}, "v": {"platform": "p", "model": "veo", "modalities": {"output": ["video"]}, "path": "/v1/images/generations"}}}');

        $audio = $config->mediaModel(AdaConfig::OUTPUT_AUDIO);
        $video = $config->mediaModel(AdaConfig::OUTPUT_VIDEO);
        self::assertNotNull($audio);
        self::assertNotNull($video);
        self::assertSame('tts', $audio['model']);
        self::assertSame(['voice' => 'nova'], $audio['options']);
        self::assertSame('/v1/images/generations', $video['path']);
        self::assertNull($config->mediaModel(AdaConfig::OUTPUT_IMAGE));
    }

    public function testTwoVideoModelsAreRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('both have "modalities.output": "video"');

        $this->config('{"platforms": {"p": {"base_url": "https://x"}}, "models": {"a": {"platform": "p", "model": "x", "modalities": {"output": ["video"]}}, "b": {"platform": "p", "model": "y", "modalities": {"output": ["video"]}}}}')->models();
    }

    public function testTwoImageModelsAreRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('both have "modalities.output": "image"');

        $this->config('{"platforms": {"p": {"base_url": "https://x"}}, "models": {"a": {"platform": "p", "model": "x", "modalities": {"output": ["image"]}}, "b": {"platform": "p", "model": "y", "modalities": {"output": ["image"]}}}}')->models();
    }

    public function testAnImageModelMayOverrideItsApiPath(): void
    {
        $config = $this->config('{"platforms": {"p": {"base_url": "https://x"}}, "models": {"m": {"platform": "p", "model": "x", "modalities": {"output": ["image"]}, "path": "/v1beta/openai/images/generations"}}}');

        $model = $config->mediaModel(AdaConfig::OUTPUT_IMAGE);
        self::assertNotNull($model);
        self::assertSame('/v1beta/openai/images/generations', $model['path']);
    }

    public function testAPathOnATextModelIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('only applies to a model with a non-text "modalities.output"');

        $this->config('{"platforms": {"p": {"base_url": "https://x"}}, "models": {"m": {"platform": "p", "model": "x", "path": "/v1/chat"}}}')->models();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPaths(): iterable
    {
        yield 'relative' => ['"images"'];
        yield 'query' => ['"/images?x=1"'];
        yield 'fragment' => ['"/images#a"'];
        yield 'space' => ['"/my images"'];
        yield 'parent segment' => ['"/a/../b"'];
        yield 'not a string' => ['42'];
    }

    #[DataProvider('invalidPaths')]
    public function testAMalformedPathIsRefused(string $path): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('key "path" must be an absolute path');

        $this->config('{"platforms": {"p": {"base_url": "https://x"}}, "models": {"m": {"platform": "p", "model": "x", "modalities": {"output": ["image"]}, "path": '.$path.'}}}')->models();
    }

    public function testVisionDefaultsToFalseAndReachesTheTier(): void
    {
        $config = $this->config('{
            "platforms": {"p": {"base_url": "https://x"}},
            "models": {"blind": {"platform": "p", "model": "a"}, "seer": {"platform": "p", "model": "b", "modalities": {"input": ["text", "image"]}}},
            "agents": {"blind": {"model": "blind"}, "seer": {"model": "seer"}}
        }');

        self::assertFalse($config->models()['blind']['vision']);
        self::assertTrue($config->models()['seer']['vision']);
        self::assertFalse($config->agentTiers()['blind']['vision']);
        self::assertTrue($config->agentTiers()['seer']['vision']);
    }

    public function testAnImageInputOnAnImageModelIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('reads images ("modalities.input") only when its "modalities.output" is "text"');

        $this->config('{"platforms": {"p": {"base_url": "https://x"}}, "models": {"m": {"platform": "p", "model": "a", "modalities": {"input": ["text", "image"], "output": ["image"]}}}}')->models();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidModalities(): iterable
    {
        yield 'not an object' => ['"image"', 'must be a JSON object'];
        yield 'a list' => ['["text"]', 'must be a JSON object'];
        yield 'unknown key' => ['{"inputs": ["text"]}', 'unknown key "inputs"'];
        yield 'unknown input' => ['{"input": ["text", "video"]}', 'key "modalities.input" must be a non-empty list'];
        yield 'empty input' => ['{"input": []}', 'key "modalities.input" must be a non-empty list'];
        yield 'input not a list' => ['{"input": "text"}', 'key "modalities.input" must be a non-empty list'];
        yield 'duplicate input' => ['{"input": ["text", "text"]}', 'key "modalities.input" must be a non-empty list'];
        yield 'input without text' => ['{"input": ["image"]}', 'must include "text"'];
        yield 'unknown output' => ['{"output": ["music"]}', 'key "modalities.output" must be a non-empty list'];
        yield 'two outputs' => ['{"output": ["text", "image"]}', 'exactly one value'];
    }

    #[DataProvider('invalidModalities')]
    public function testMalformedModalitiesAreRefused(string $modalities, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->config('{"platforms": {"p": {"base_url": "https://x"}}, "models": {"m": {"platform": "p", "model": "a", "modalities": '.$modalities.'}}}')->models();
    }

    public function testModalitiesDefaultToTextInAndOut(): void
    {
        $model = $this->config('{"platforms": {"p": {"base_url": "https://x"}}, "models": {"m": {"platform": "p", "model": "a"}, "o": {"platform": "p", "model": "b", "modalities": {"output": ["text"]}}}}')->models();

        self::assertSame('text', $model['m']['output']);
        self::assertFalse($model['m']['vision']);
        self::assertFalse($model['o']['vision']);
    }

    private const string VOICE_MODELS = '"platforms": {"p": {"base_url": "https://x"}}, "models": {"chat": {"platform": "p", "model": "c"}, "whisper": {"platform": "p", "model": "whisper-1", "modalities": {"input": ["audio"]}, "quota_cost": 500, "privacy": "private"}, "tts": {"platform": "p", "model": "tts", "modalities": {"output": ["audio"]}}}';

    public function testAModelThatReadsAudioIsTheTranscriptionModel(): void
    {
        $config = $this->config('{'.self::VOICE_MODELS.', "agents": {"main": {"model": "chat"}}}');
        $config->validate();

        $model = $config->mediaModel(AdaConfig::OUTPUT_TRANSCRIPTION);
        self::assertNotNull($model);
        self::assertSame('whisper-1', $model['model']);
        self::assertSame(500, $model['quota_cost']);
        self::assertSame('private', $model['privacy']);
        self::assertSame('tts', $config->mediaModel(AdaConfig::OUTPUT_AUDIO)['model'] ?? null);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidTranscriptionSetups(): iterable
    {
        yield 'audio next to text' => ['"models": {"m": {"platform": "p", "model": "a", "modalities": {"input": ["text", "audio"]}}}', 'reads audio ("modalities.input") only as a transcription model'];
        yield 'audio in, audio out' => ['"models": {"m": {"platform": "p", "model": "a", "modalities": {"input": ["audio"], "output": ["audio"]}}}', 'only as a transcription model'];
        yield 'two transcription models' => ['"models": {"a": {"platform": "p", "model": "a", "modalities": {"input": ["audio"]}}, "b": {"platform": "p", "model": "b", "modalities": {"input": ["audio"]}}}', 'models "a" and "b" both have "modalities.input": "audio". At most one model may transcribe.'];
        yield 'a tier on it' => ['"models": {"w": {"platform": "p", "model": "a", "modalities": {"input": ["audio"]}}}, "agents": {"main": {"model": "w"}}', 'whose "modalities.input" is "audio": a tier chats'];
        yield 'the memory model' => ['"models": {"w": {"platform": "p", "model": "a", "modalities": {"input": ["audio"]}}}, "advanced": {"memory": {"model": "w"}}', 'whose "modalities.input" is "audio": memory tasks write text'];
        yield 'reasoning' => ['"models": {"w": {"platform": "p", "model": "a", "modalities": {"input": ["audio"]}, "reasoning": {"low": {}}}}', 'so it cannot declare "reasoning"'];
    }

    #[DataProvider('invalidTranscriptionSetups')]
    public function testATranscriptionModelOnlyTranscribes(string $sections, string $message): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage($message);

        $this->config('{"platforms": {"p": {"base_url": "https://x"}}, '.$sections.'}')->validate();
    }

    public function testVoiceDefaultsToNoReadingAloud(): void
    {
        self::assertSame(['max_seconds' => 120, 'read_aloud' => false, 'read_aloud_max_chars' => 4000], $this->config('{}')->voice());
    }

    public function testVoiceIsReadFromAdvanced(): void
    {
        $config = $this->config('{'.self::VOICE_MODELS.', "advanced": {"voice": {"max_seconds": 60, "read_aloud": true, "read_aloud_max_chars": 1500}}}');
        $config->validate();

        self::assertSame(['max_seconds' => 60, 'read_aloud' => true, 'read_aloud_max_chars' => 1500], $config->voice());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidVoice(): iterable
    {
        yield 'unknown key' => ['{"transcription_model": "whisper"}', 'advanced.voice.transcription_model'];
        yield 'too long a recording' => ['{"max_seconds": 3600}', '"advanced.voice.max_seconds" must be a whole number between 5 and 600'];
        yield 'not a number' => ['{"read_aloud_max_chars": "4000"}', '"advanced.voice.read_aloud_max_chars" must be a whole number between 200 and 20000'];
        yield 'not a boolean' => ['{"read_aloud": "yes"}', '"advanced.voice.read_aloud" must be true or false'];
        yield 'a voice without an audio model' => ['{"read_aloud": true}', '"advanced.voice.read_aloud" needs a model whose "modalities.output" is "audio"'];
    }

    #[DataProvider('invalidVoice')]
    public function testAnInvalidVoiceIsRefused(string $voice, string $message): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage($message);

        $this->config('{"advanced": {"voice": '.$voice.'}}')->validate();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function removedModelKeys(): iterable
    {
        yield 'output' => ['"output": "image"'];
        yield 'vision' => ['"vision": false'];
    }

    #[DataProvider('removedModelKeys')]
    public function testAModelKeyReplacedByModalitiesIsRefused(string $legacy): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('carries the removed');
        $this->expectExceptionMessage('modalities');

        $this->config('{"platforms": {"p": {"base_url": "https://x"}}, "models": {"m": {"platform": "p", "model": "a", '.$legacy.'}}}')->models();
    }

    public function testTheMemoryFallbackCarriesTheVisionOfTheDefaultTier(): void
    {
        $config = $this->config('{
            "platforms": {"p": {"base_url": "https://x"}},
            "models": {"seer": {"platform": "p", "model": "b", "modalities": {"input": ["text", "image"]}}},
            "agents": {"seer": {"model": "seer"}}
        }');

        self::assertTrue($config->memoryModel()['vision'] ?? false);
    }

    public function testModelsDefaultsOptionsToAnEmptyArray(): void
    {
        $config = $this->config('{
            "platforms": {"scaleway": {"base_url": "https://api.scaleway.ai/v1"}},
            "models": {"plain": {"platform": "scaleway", "model": "glm-5.2"}}
        }');

        self::assertSame([], $config->models()['plain']['options']);
    }

    public function testModelsDefaultInlineMemoryToTrue(): void
    {
        $config = $this->config('{
            "platforms": {"scaleway": {"base_url": "https://api.scaleway.ai/v1"}},
            "models": {"plain": {"platform": "scaleway", "model": "glm-5.2"}}
        }');

        self::assertTrue($config->models()['plain']['inline_memory']);
    }

    public function testAgentTiersCarryTheReferencedModelsInlineMemoryFlag(): void
    {
        $config = $this->config('{
            "platforms": {"home": {"base_url": "http://home:8080"}},
            "models": {"slow": {"platform": "home", "model": "qwen", "inline_memory": false}},
            "agents": {"private": {"model": "slow"}}
        }');

        self::assertFalse($config->models()['slow']['inline_memory']);
        self::assertFalse($config->agentTiers()['private']['inline_memory']);
    }

    public function testAModelCarriesItsOwnContextBudgetIntoItsTiers(): void
    {
        $config = $this->config('{
            "platforms": {"p": {"base_url": "https://x"}},
            "models": {"big": {"platform": "p", "model": "glm", "context_budget_tokens": 100000}, "plain": {"platform": "p", "model": "m"}},
            "agents": {"expert": {"model": "big"}, "fast": {"model": "plain"}}
        }');

        self::assertSame(100000, $config->models()['big']['context_budget_tokens']);
        self::assertSame(100000, $config->agentTiers()['expert']['context_budget_tokens']);
        self::assertNull($config->agentTiers()['fast']['context_budget_tokens']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidContextBudgets(): iterable
    {
        yield 'negative' => ['-1'];
        yield 'a string' => ['"big"'];
        yield 'a fraction' => ['2.5'];
    }

    #[DataProvider('invalidContextBudgets')]
    public function testModelsThrowsWhenTheContextBudgetIsNotAWholeNumber(string $value): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('key "context_budget_tokens" must be a whole number');

        $this->config('{
            "platforms": {"p": {"base_url": "https://x"}},
            "models": {"plain": {"platform": "p", "model": "m", "context_budget_tokens": '.$value.'}}
        }')->models();
    }

    public function testModelsThrowsWhenInlineMemoryIsNotABoolean(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('key "inline_memory" must be a boolean');

        $this->config('{
            "platforms": {"scaleway": {"base_url": "https://api.scaleway.ai/v1"}},
            "models": {"plain": {"platform": "scaleway", "model": "glm-5.2", "inline_memory": "no"}}
        }')->models();
    }

    public function testTheStandardProfileIsTheHistoricalBehaviour(): void
    {
        $model = $this->config('{
            "platforms": {"home": {"base_url": "http://home:8080"}},
            "models": {"plain": {"platform": "home", "model": "a"}}
        }')->models()['plain'];

        self::assertTrue($model['inline_memory']);
        self::assertFalse($model['static_tools']);
        self::assertFalse($model['compact_prompt']);
        self::assertSame([], $model['exclude_tools']);
    }

    public function testTheSmallProfileSetsItsPresetsAndTheTiersCarryThem(): void
    {
        $config = $this->config('{
            "platforms": {"home": {"base_url": "http://home:8080"}},
            "models": {"slow": {"platform": "home", "model": "b", "profile": "small"}},
            "agents": {"private": {"model": "slow"}}
        }');

        foreach ([$config->models()['slow'], $config->agentTiers()['private']] as $row) {
            self::assertFalse($row['inline_memory']);
            self::assertTrue($row['static_tools']);
            self::assertTrue($row['compact_prompt']);
            self::assertSame(AdaConfig::PROFILES['small']['exclude_tools'], $row['exclude_tools']);
        }
    }

    public function testTheSmallProfileExcludesTheFilesNotificationAndNewsTools(): void
    {
        $excluded = AdaConfig::PROFILES['small']['exclude_tools'];

        foreach (['csv_create', 'xlsx_create', 'docx_create', 'pdf_create', 'file_create', 'notify_user', 'news_headlines', 'news_search'] as $tool) {
            self::assertContains($tool, $excluded);
        }
        self::assertSame([], AdaConfig::PROFILES['standard']['exclude_tools']);
    }

    public function testExcludeToolsOnAModelReplacesTheProfilesList(): void
    {
        $config = $this->config('{
            "platforms": {"home": {"base_url": "http://home:8080"}},
            "models": {
                "mine": {"platform": "home", "model": "a", "profile": "small", "exclude_tools": ["image_generate"]},
                "all": {"platform": "home", "model": "b", "profile": "small", "exclude_tools": []}
            }
        }');

        self::assertSame(['image_generate'], $config->models()['mine']['exclude_tools']);
        self::assertSame([], $config->models()['all']['exclude_tools']);
    }

    public function testAnExplicitKeyOverridesTheProfile(): void
    {
        $model = $this->config('{
            "platforms": {"home": {"base_url": "http://home:8080"}},
            "models": {"slow": {"platform": "home", "model": "b", "profile": "small", "tool_disclosure": "progressive", "inline_memory": true, "compact_prompt": false, "exclude_tools": ["image_generate", "image_generate", "video_generate"]}}
        }')->models()['slow'];

        self::assertTrue($model['inline_memory']);
        self::assertFalse($model['static_tools']);
        self::assertFalse($model['compact_prompt']);
        self::assertSame(['image_generate', 'video_generate'], $model['exclude_tools']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidProfileKeys(): iterable
    {
        yield 'unknown profile' => ['"profile": "tiny"'];
        yield 'profile not a string' => ['"profile": 3'];
        yield 'unknown disclosure' => ['"tool_disclosure": "always"'];
        yield 'compact_prompt not a boolean' => ['"compact_prompt": "yes"'];
        yield 'exclude_tools not a list' => ['"exclude_tools": {"a": "image_generate"}'];
        yield 'exclude_tools with a non-string' => ['"exclude_tools": [1]'];
        yield 'exclude_tools with a bad name' => ['"exclude_tools": ["Image Generate"]'];
    }

    #[DataProvider('invalidProfileKeys')]
    public function testModelsThrowOnAnInvalidProfileKey(string $keys): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/model "slow" key "(profile|tool_disclosure|compact_prompt|exclude_tools)"/');

        $this->config('{
            "platforms": {"home": {"base_url": "http://home:8080"}},
            "models": {"slow": {"platform": "home", "model": "b", '.$keys.'}}
        }')->models();
    }

    public function testModelsThrowsOnUnknownPlatform(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unknown platform "acme"');

        $this->config('{"models": {"m": {"platform": "acme", "model": "x"}}}')->models();
    }

    public function testModelsThrowsWhenPlatformMissing(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('missing a "platform"');

        $this->config('{"models": {"m": {"model": "x"}}}')->models();
    }

    public function testModelsThrowsWhenModelMissing(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('missing a "model"');

        $this->config('{
            "platforms": {"scaleway": {"base_url": "https://api.scaleway.ai/v1"}},
            "models": {"m": {"platform": "scaleway"}}
        }')->models();
    }

    public function testModelsThrowsOnInvalidModelName(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid model name');

        $this->config('{"models": {"Bad_Name": {"platform": "x", "model": "y"}}}')->models();
    }

    public function testModelsThrowsOnNonObjectEntry(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must be a JSON object');

        $this->config('{"models": {"m": true}}')->models();
    }

    public function testModelsThrowsOnNonObjectOptions(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"options" must be a JSON object');

        $this->config('{
            "platforms": {"scaleway": {"base_url": "https://api.scaleway.ai/v1"}},
            "models": {"m": {"platform": "scaleway", "model": "x", "options": "nope"}}
        }')->models();
    }

    public function testModelsReturnsEmptyWhenNoModelsSection(): void
    {
        self::assertSame([], $this->config('{}')->models());
    }

    // ──────────────────────────────────────────────────────────────
    //  removed: advanced.utility
    // ──────────────────────────────────────────────────────────────

    public function testTheRemovedUtilitySectionIsRefusedWithWhatToDoInstead(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"advanced.utility" was removed');

        $this->config('{"advanced": {"utility": {"model": "tiny"}}}');
    }

    public function testTheUtilityFlagOnAModelIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('carries the removed "utility" key. Declare "advanced": {"memory": {"model": "a"}}');

        $this->config('{
            "platforms": {"openai": {"base_url": "https://api.openai.com/v1"}},
            "models": {"a": {"platform": "openai", "model": "a", "utility": true}}
        }')->models();
    }

    // ──────────────────────────────────────────────────────────────
    //  advanced.memory.dream
    // ──────────────────────────────────────────────────────────────

    public function testTheDreamIsConfiguredThroughEnvVars(): void
    {
        $env = $this->config('{"advanced": {"memory": {"dream": {"enabled": true, "every_days": 3, "conversations": 5}}}}')->toEnvVars();

        self::assertSame('1', $env['ADA_MEMORY_DREAM_ENABLED']);
        self::assertSame('3', $env['ADA_MEMORY_DREAM_EVERY_DAYS']);
        self::assertSame('5', $env['ADA_MEMORY_DREAM_CONVERSATIONS']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidDreamSections(): iterable
    {
        yield 'not an object' => ['true', 'must be a JSON object'];
        yield 'a list' => ['[1]', 'must be a JSON object'];
        yield 'enabled not a boolean' => ['{"enabled": "yes"}', 'must be true or false'];
        yield 'zero days' => ['{"every_days": 0}', 'every_days" must be a whole number'];
        yield 'conversations not a number' => ['{"conversations": "many"}', 'conversations" must be a whole number'];
    }

    #[DataProvider('invalidDreamSections')]
    public function testAMalformedDreamSectionIsRefused(string $dream, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->config('{"advanced": {"memory": {"dream": '.$dream.'}}}')->toEnvVars();
    }

    // ──────────────────────────────────────────────────────────────
    //  advanced.memory.model
    // ──────────────────────────────────────────────────────────────

    private const MEMORY_MODEL_SECTION = '
        "platforms": {"p": {"base_url": "https://x"}, "big": {"base_url": "https://big"}},
        "models": {
            "tiny": {"platform": "p", "model": "qwen3-4b", "privacy": "public"},
            "large": {"platform": "big", "model": "qwen3-30b", "privacy": "private"},
            "flux": {"platform": "p", "model": "f", "modalities": {"output": ["image"]}}
        }';

    public function testTheMemoryModelIsTheOneNamedByTheMemorySection(): void
    {
        $own = $this->config('{'.self::MEMORY_MODEL_SECTION.', "advanced": {"memory": {"model": "large"}}}');

        self::assertSame('qwen3-30b', $own->memoryModel()['model'] ?? null);
        self::assertSame('big', $own->memoryModel()['platform']);
        self::assertSame('private', $own->memoryModel()['privacy']);
    }

    public function testWithoutAMemoryModelTheDefaultTiersOneIsUsed(): void
    {
        $config = $this->config('{"platforms": {"p": {"base_url": "https://x"}}, "models": {"m": {"platform": "p", "model": "a"}}, "agents": {"fast": {"model": "m", "label": "Fast"}}}');

        self::assertSame('a', $config->memoryModel()['model'] ?? null);
    }

    public function testTheMemoryModelCarriesTheModelsReasoningModes(): void
    {
        $model = $this->config('{
            "platforms": {"tiny": {"base_url": "http://127.0.0.1:9"}},
            "models": {"t": {"platform": "tiny", "model": "qwen3-4b", "reasoning": {"off": {"options": {"reasoning_effort": "none"}}, "deep": {"options": {"reasoning_effort": "high"}}}}},
            "advanced": {"memory": {"model": "t"}}
        }')->memoryModel();

        self::assertNotNull($model);
        self::assertSame(['off', 'deep'], array_keys($model['reasoning'] ?? []));
        self::assertTrue($model['reasoning']['off']['is_internal']);
    }

    public function testTheMemoryModelResolvesWithoutAnyAgentTier(): void
    {
        // no chat is possible, but the memory folds still have a model to run on
        $model = $this->config('{'.self::MEMORY_MODEL_SECTION.', "advanced": {"memory": {"model": "large"}}}')->memoryModel();

        self::assertSame('qwen3-30b', $model['model'] ?? null);
    }

    public function testTheMemoryModelIsNullWhenNothingIsConfigured(): void
    {
        self::assertNull($this->config('{}')->memoryModel());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidMemoryModels(): iterable
    {
        yield 'not a string' => ['3', 'must name an entry of "models"'];
        yield 'empty' => ['""', 'must name an entry of "models"'];
        yield 'unknown model' => ['"ghost"', 'unknown model "ghost"'];
        yield 'image model' => ['"flux"', 'whose "modalities.output" is "image"'];
    }

    #[DataProvider('invalidMemoryModels')]
    public function testAMemoryModelThatIsNotATextModelIsRefused(string $model, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->config('{'.self::MEMORY_MODEL_SECTION.', "advanced": {"memory": {"model": '.$model.'}}}')->models();
    }

    // ──────────────────────────────────────────────────────────────
    //  models.<name>.reasoning — arbitrarily many, freely named modes
    // ──────────────────────────────────────────────────────────────

    private function reasoningConfig(string $reasoning): AdaConfig
    {
        return $this->config('{
            "platforms": {"scaleway": {"base_url": "https://api.scaleway.ai"}},
            "models": {"thinker": {"platform": "scaleway", "model": "glm-5.2", "reasoning": '.$reasoning.'}},
            "agents": {"expert": {"model": "thinker"}}
        }');
    }

    public function testModelsParsesReasoningModes(): void
    {
        $config = $this->reasoningConfig('{
            "off": {"label": "Off", "options": {"reasoning_effort": "none"}},
            "deep": {"label": "Deep", "description": "Slowest", "options": {"reasoning_effort": "high"}}
        }');

        self::assertSame([
            'off' => ['label' => 'Off', 'description' => '', 'options' => ['reasoning_effort' => 'none'], 'is_internal' => true, 'is_default' => true],
            'deep' => ['label' => 'Deep', 'description' => 'Slowest', 'options' => ['reasoning_effort' => 'high'], 'is_internal' => false, 'is_default' => false],
        ], $config->models()['thinker']['reasoning']);
    }

    public function testAFlaggedReasoningModeIsTheDefaultWhateverItsPosition(): void
    {
        $modes = $this->reasoningConfig('{"off": {}, "balanced": {"default": true}, "deep": {}}')->models()['thinker']['reasoning'];

        self::assertSame(['off', 'balanced', 'deep'], array_keys($modes));
        self::assertSame([false, true, false], array_column($modes, 'is_default'));
    }

    public function testTheFirstReasoningModeIsTheDefaultWithoutAFlag(): void
    {
        $modes = $this->reasoningConfig('{"off": {}, "deep": {}}')->models()['thinker']['reasoning'];

        self::assertSame([true, false], array_column($modes, 'is_default'));
    }

    public function testInternalTasksFollowTheFlaggedDefaultMode(): void
    {
        $modes = $this->reasoningConfig('{"off": {}, "balanced": {"default": true}}')->models()['thinker']['reasoning'];

        self::assertTrue($modes['balanced']['is_internal']);
        self::assertFalse($modes['off']['is_internal']);
    }

    public function testTwoDefaultReasoningModesAreRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('are both marked "default": true');

        $this->reasoningConfig('{"a": {"default": true}, "b": {"default": true}}')->models();
    }

    public function testTheReasoningDefaultFlagMustBeABoolean(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('key "default" must be a boolean');

        $this->reasoningConfig('{"a": {"default": "yes"}}')->models();
    }

    public function testModelsSupportsMoreThanTwoReasoningModes(): void
    {
        $config = $this->reasoningConfig('{"off": {}, "low": {}, "medium": {}, "high": {}}');

        self::assertSame(['off', 'low', 'medium', 'high'], array_keys($config->models()['thinker']['reasoning']));
    }

    public function testModelsPreservesReasoningModeDeclarationOrder(): void
    {
        // declaration order is UI order, and the first mode is the default
        $config = $this->reasoningConfig('{"zzz": {}, "aaa": {}}');

        self::assertSame(['zzz', 'aaa'], array_keys($config->models()['thinker']['reasoning']));
    }

    public function testModelsDefaultsAReasoningModeLabelToItsName(): void
    {
        $config = $this->reasoningConfig('{"deep": {}}');

        self::assertSame('deep', $config->models()['thinker']['reasoning']['deep']['label']);
    }

    public function testModelsDefaultsReasoningModeOptionsToAnEmptyArray(): void
    {
        // a bare {} is a legitimate mode: "whatever the provider does by default"
        $config = $this->reasoningConfig('{"provider-default": {}, "deep": {"options": {"reasoning_effort": "high"}}}');

        self::assertSame([], $config->models()['thinker']['reasoning']['provider-default']['options']);
    }

    public function testTheFirstDeclaredReasoningModeRunsInternalTasks(): void
    {
        $config = $this->reasoningConfig('{"off": {}, "deep": {}}');
        $modes = $config->models()['thinker']['reasoning'];

        self::assertTrue($modes['off']['is_internal']);
        self::assertFalse($modes['deep']['is_internal']);
    }

    public function testAnExplicitInternalFlagOverridesTheFirstReasoningMode(): void
    {
        $config = $this->reasoningConfig('{"deep": {}, "off": {"internal": true}}');
        $modes = $config->models()['thinker']['reasoning'];

        self::assertFalse($modes['deep']['is_internal']);
        self::assertTrue($modes['off']['is_internal']);
    }

    public function testModelsThrowsWhenTwoReasoningModesAreInternal(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('are both marked "internal": true');

        $this->reasoningConfig('{"a": {"internal": true}, "b": {"internal": true}}')->models();
    }

    public function testModelsThrowsOnANonBooleanInternalFlag(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('key "internal" must be a boolean');

        $this->reasoningConfig('{"a": {"internal": "yes"}}')->models();
    }

    public function testModelsLeavesReasoningNullWhenNotDeclared(): void
    {
        $config = $this->config('{
            "platforms": {"scaleway": {"base_url": "https://api.scaleway.ai"}},
            "models": {"plain": {"platform": "scaleway", "model": "glm-5.2"}}
        }');

        self::assertNull($config->models()['plain']['reasoning']);
    }

    public function testModelsThrowsOnNonObjectReasoning(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"reasoning" must be a JSON object');

        $this->reasoningConfig('"high"')->models();
    }

    public function testModelsThrowsOnAnEmptyReasoningDeclaration(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('declares an empty "reasoning" object');

        $this->reasoningConfig('{}')->models();
    }

    public function testModelsThrowsOnAnInvalidReasoningModeName(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid reasoning mode name "Deep_Think"');

        $this->reasoningConfig('{"Deep_Think": {}}')->models();
    }

    public function testModelsThrowsOnANonObjectReasoningMode(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('reasoning mode "deep" must be a JSON object');

        $this->reasoningConfig('{"deep": "high"}')->models();
    }

    public function testModelsThrowsOnNonObjectReasoningModeOptions(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('reasoning mode "deep" key "options" must be a JSON object');

        $this->reasoningConfig('{"deep": {"options": "high"}}')->models();
    }

    public function testAgentTiersCarryTheReferencedModelsReasoningModes(): void
    {
        $config = $this->reasoningConfig('{"off": {"options": {"reasoning_effort": "none"}}, "deep": {"options": {"reasoning_effort": "high"}}}');

        self::assertSame(['off', 'deep'], array_keys($config->agentTiers()['expert']['reasoning']));
    }

    // ──────────────────────────────────────────────────────────────
    //  platforms
    // ──────────────────────────────────────────────────────────────

    public function testPlatformsParsesBaseUrlAndApiKey(): void
    {
        $config = $this->config('{"platforms": {"scaleway": {"base_url": "https://api.scaleway.ai/v1", "api_key": "sk"}}}');

        self::assertSame([
            'scaleway' => ['type' => ProviderType::GENERIC, 'base_url' => 'https://api.scaleway.ai/v1', 'api_key' => 'sk', 'region' => null, 'cache_retention' => null],
        ], $config->platforms());
    }

    public function testAProviderWithABridgeOfItsOwnNeedsOnlyItsKey(): void
    {
        $platforms = $this->config('{"platforms": {
            "claude": {"type": "anthropic", "api_key": "k"},
            "proxied": {"type": "gemini", "base_url": "https://gateway.example", "api_key": "k"},
            "openai": {"type": "openai", "api_key": "sk-k"}
        }}')->platforms();

        self::assertSame(['type' => ProviderType::ANTHROPIC, 'base_url' => 'https://api.anthropic.com', 'api_key' => 'k', 'region' => null, 'cache_retention' => null], $platforms['claude']);
        self::assertSame('https://gateway.example', $platforms['proxied']['base_url']);
        self::assertSame('https://api.openai.com', $platforms['openai']['base_url']);
    }

    public function testOpenAiIsReachedInItsRegionAndAnthropicKeepsItsCacheAsLongAsAsked(): void
    {
        $platforms = $this->config('{"platforms": {
            "claude": {"type": "anthropic", "api_key": "k", "cache_retention": "long"},
            "gpt": {"type": "openai", "api_key": "sk-k", "region": "EU"}
        }}')->platforms();

        self::assertSame('long', $platforms['claude']['cache_retention']);
        // the address the Test button and the media calls go to, like the bridge's own
        self::assertSame(['EU', 'https://eu.api.openai.com'], [$platforms['gpt']['region'], $platforms['gpt']['base_url']]);
    }

    #[DataProvider('provideRefusedPlatforms')]
    public function testAProviderOfAnUnknownOrMisusedTypeIsRefused(string $platforms, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->config('{"platforms": '.$platforms.', "models": {"draw": {"platform": "p", "model": "imagen", "modalities": {"output": ["image"]}}}}')->models();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideRefusedPlatforms(): iterable
    {
        yield 'a type nobody knows' => ['{"p": {"type": "cohere", "api_key": "k"}}', 'must be one of "generic", "anthropic", "openai", "gemini", "mistral"'];
        yield 'a type that is not a string' => ['{"p": {"type": 3}}', 'must be one of'];
        yield 'a bridge of its own without its key' => ['{"p": {"type": "mistral"}}', 'needs an "api_key"'];
        yield 'an OpenAI key that is not one' => ['{"p": {"type": "openai", "api_key": "gsk_other"}}', 'must start with "sk-"'];
        yield 'a region nobody serves' => ['{"p": {"type": "openai", "api_key": "sk-k", "region": "ASIA"}}', 'the "region" of platform "p" must be one of "EU", "US"'];
        yield 'a region on a provider that has none' => ['{"p": {"type": "mistral", "api_key": "k", "region": "EU"}}', 'on a platform of type "openai"'];
        yield 'a cache retention nobody offers' => ['{"p": {"type": "anthropic", "api_key": "k", "cache_retention": "day"}}', 'must be one of "none", "short", "long"'];
        yield 'a cache retention on a provider that caches by itself' => ['{"p": {"type": "openai", "api_key": "sk-k", "cache_retention": "long"}}', 'on a platform of type "anthropic"'];
        yield 'an address for the one bridge that takes none' => ['{"p": {"type": "openai", "base_url": "https://gateway.example"}}', 'takes no "base_url"'];
        // the image, audio and video calls are OpenAI's: another API has to be declared as a generic server
        yield 'a media model on a provider that does not serve them' => ['{"p": {"type": "gemini", "api_key": "k"}}', 'which a platform of type "gemini" does not serve'];
    }

    public function testAMediaModelIsServedByOpenAiItself(): void
    {
        $config = $this->config('{"platforms": {"p": {"type": "openai", "api_key": "sk-k"}}, "models": {"draw": {"platform": "p", "model": "gpt-image-1", "modalities": {"output": ["image"]}}}}');

        self::assertSame('gpt-image-1', $config->mediaModel(AdaConfig::OUTPUT_IMAGE)['model'] ?? null);
    }

    public function testPlatformsDefaultsApiKeyToEmptyString(): void
    {
        $config = $this->config('{"platforms": {"local": {"base_url": "http://127.0.0.1:11434/v1"}}}');

        self::assertSame('', $config->platforms()['local']['api_key']);
    }

    public function testPlatformsThrowsWhenBaseUrlMissing(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('missing a "base_url"');

        $this->config('{"platforms": {"scaleway": {"api_key": "sk"}}}')->platforms();
    }

    public function testPlatformsThrowsOnInvalidPlatformName(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid platform name');

        $this->config('{"platforms": {"Bad_Name": {"base_url": "https://x"}}}')->platforms();
    }

    public function testPlatformsThrowsOnNonObjectEntry(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must be a JSON object');

        $this->config('{"platforms": {"scaleway": true}}')->platforms();
    }

    public function testPlatformsReturnsEmptyWhenNoPlatformsSection(): void
    {
        self::assertSame([], $this->config('{}')->platforms());
    }

    public function testALeftoverPluginsSectionExplainsTheMigration(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('the "plugins" section was removed');

        $this->config('{"plugins": {"weather": {"enabled": true}}}');
    }

    // ──────────────────────────────────────────────────────────────
    //  advanced.subagent
    // ──────────────────────────────────────────────────────────────

    private const SUBAGENT_BASE = '"platforms": {"p": {"base_url": "https://x"}}, "models": {"m": {"platform": "p", "model": "a"}}, "agents": {"fast": {"model": "m", "default": true}, "cheap": {"model": "m"}}';

    public function testTheSubagentTierIsNullWhenNothingIsConfigured(): void
    {
        self::assertNull($this->config('{'.self::SUBAGENT_BASE.'}')->subagentTier());
        self::assertNull($this->config('{'.self::SUBAGENT_BASE.', "advanced": {"subagent": {"max_delegations": 2}}}')->subagentTier());
    }

    public function testTheSubagentTierNamesAnAgentTier(): void
    {
        self::assertSame('cheap', $this->config('{'.self::SUBAGENT_BASE.', "advanced": {"subagent": {"tier": "cheap"}}}')->subagentTier());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidSubagentSections(): iterable
    {
        yield 'not an object' => ['"cheap"', 'must be a JSON object'];
        yield 'a list' => ['["cheap"]', 'must be a JSON object'];
        yield 'tier not a string' => ['{"tier": 3}', 'must name an agent tier'];
        yield 'empty tier' => ['{"tier": ""}', 'must name an agent tier'];
        yield 'unknown tier' => ['{"tier": "ghost"}', 'unknown agent tier "ghost"'];
        yield 'zero delegations' => ['{"max_delegations": 0}', 'max_delegations" must be a whole number between 1 and 10'];
        yield 'a deadline past the transport redelivery timeout' => ['{"max_duration": 1200}', 'max_duration" must be a whole number between 1 and 900'];
        yield 'a deadline that disables the clock' => ['{"max_duration": 0}', 'max_duration" must be a whole number between 1 and 900'];
        yield 'a negative direct read budget' => ['{"direct_reads": -1}', 'direct_reads" must be a whole number between 0 and 20'];
        yield 'a fractional tool budget' => ['{"max_tool_calls": 2.5}', 'max_tool_calls" must be a whole number'];
        yield 'a string output budget' => ['{"max_output_tokens": "big"}', 'max_output_tokens" must be a whole number'];
    }

    #[DataProvider('invalidSubagentSections')]
    public function testAMalformedSubagentSectionIsRefused(string $subagent, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->config('{'.self::SUBAGENT_BASE.', "advanced": {"subagent": '.$subagent.'}}')->subagentTier();
    }

    public function testToEnvVarsAppliesDefaultsForTheSubagentKeys(): void
    {
        $env = $this->config('{}')->toEnvVars();

        self::assertSame('3', $env['ADA_SUBAGENT_MAX_DELEGATIONS']);
        self::assertSame('10', $env['ADA_SUBAGENT_MAX_TOOL_CALLS']);
        self::assertSame('4096', $env['ADA_SUBAGENT_MAX_OUTPUT_TOKENS']);
        self::assertSame('600', $env['ADA_SUBAGENT_MAX_DURATION']);
        self::assertSame('3', $env['ADA_SUBAGENT_DIRECT_READS']);
    }

    public function testToEnvVarsReadsTheSubagentKeysFromAdvanced(): void
    {
        $env = $this->config('{"advanced": {"subagent": {"max_delegations": 8, "max_tool_calls": 12, "max_output_tokens": 8192, "max_duration": 700, "direct_reads": 0}}}')->toEnvVars();

        self::assertSame('8', $env['ADA_SUBAGENT_MAX_DELEGATIONS']);
        self::assertSame('12', $env['ADA_SUBAGENT_MAX_TOOL_CALLS']);
        self::assertSame('8192', $env['ADA_SUBAGENT_MAX_OUTPUT_TOKENS']);
        self::assertSame('700', $env['ADA_SUBAGENT_MAX_DURATION']);
        self::assertSame('0', $env['ADA_SUBAGENT_DIRECT_READS']);
    }

    // ──────────────────────────────────────────────────────────────
    //  toEnvVars
    // ──────────────────────────────────────────────────────────────

    public function testToEnvVarsFlattensGroupedValues(): void
    {
        $env = $this->config('{
            "platforms": {"mistral": {"base_url": "https://api.mistral.ai/v1", "api_key": "sk-mistral"}},
            "advanced": {"memory": {"keep_recent": 8}, "http_timeout": 120}
        }')->toEnvVars();

        self::assertSame('8', $env['ADA_MEMORY_KEEP_RECENT']);
        self::assertSame('120', $env['ADA_HTTP_TIMEOUT']);
    }

    public function testAProviderKeyNeverBecomesAnEnvVar(): void
    {
        $env = $this->config('{"platforms": {"scaleway": {"base_url": "https://api.scaleway.ai/v1", "api_key": "sk-secret"}}}')->toEnvVars();

        // the providers are built at runtime by App\Ai\Platform\ConfiguredPlatforms, straight from the document
        self::assertNotContains('sk-secret', $env);
        self::assertSame([], array_filter(array_keys($env), static fn (string $key): bool => str_starts_with($key, 'ADA_PLATFORM_')));
    }

    public function testSsoProvidersAreReadWithTheirDefaults(): void
    {
        $providers = $this->config('{"sso": {
            "authelia": {"issuer": " https://auth.example.com/ ", "client_id": "ada", "client_secret": "s3cret"},
            "company-sso": {"label": "Company", "link_by_email": false, "auto_create": true, "allow_private_network": true}
        }}')->ssoProviders();

        self::assertSame(['authelia', 'company-sso'], array_keys($providers));
        self::assertSame(
            ['label' => 'Authelia', 'issuer' => 'https://auth.example.com', 'client_id' => 'ada', 'client_secret' => 's3cret', 'link_by_email' => true, 'auto_create' => false, 'allow_private_network' => false],
            $providers['authelia'],
        );
        self::assertSame(
            ['label' => 'Company', 'issuer' => '', 'client_id' => '', 'client_secret' => '', 'link_by_email' => false, 'auto_create' => true, 'allow_private_network' => true],
            $providers['company-sso'],
        );
        self::assertSame([], $this->config('{}')->ssoProviders());
    }

    #[DataProvider('invalidSsoSections')]
    public function testAMalformedSsoSectionIsRefused(string $json, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->config($json)->ssoProviders();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidSsoSections(): iterable
    {
        yield 'a list' => ['{"sso": ["authelia"]}', '"sso" must be a JSON object keyed by provider id'];
        yield 'an id the URLs cannot carry' => ['{"sso": {"My_Sso": {}}}', 'invalid SSO provider id "My_Sso"'];
        yield 'a provider that is not an object' => ['{"sso": {"authelia": true}}', '"sso.authelia" must be a JSON object'];
        yield 'an unknown key' => ['{"sso": {"authelia": {"secret": "s3cret"}}}', 'unknown key "sso.authelia.secret"'];
        yield 'a secret that is not a string' => ['{"sso": {"authelia": {"client_secret": 12}}}', '"sso.authelia.client_secret" must be a string'];
        yield 'a flag that is not a boolean' => ['{"sso": {"authelia": {"auto_create": "yes"}}}', '"sso.authelia.auto_create" must be true or false'];
    }

    public function testChannelsAreReadWithTheirPrivacyAndTheirOwnKeys(): void
    {
        $channels = $this->config('{"channels": {
            "mattermost": {"base_url": "https://chat.example.com", "bot_token": "t0ken", "privacy": "private"},
            "telegram": {"bot_token": "123:abc"}
        }}')->channels();

        self::assertSame([
            'mattermost' => ['privacy' => 'private', 'options' => ['base_url' => 'https://chat.example.com', 'bot_token' => 't0ken']],
            'telegram' => ['privacy' => 'public', 'options' => ['bot_token' => '123:abc']],
        ], $channels);
        self::assertSame([], $this->config('{}')->channels());
    }

    #[DataProvider('invalidChannelSections')]
    public function testAMalformedChannelsSectionIsRefused(string $json, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->config($json)->channels();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidChannelSections(): iterable
    {
        yield 'a list' => ['{"channels": ["mattermost"]}', '"channels" must be a JSON object keyed by platform'];
        yield 'a name a URL cannot carry' => ['{"channels": {"Matter_Most": {}}}', 'invalid channel name "Matter_Most"'];
        yield 'a platform that is not an object' => ['{"channels": {"mattermost": true}}', '"channels.mattermost" must be a JSON object'];
        yield 'an unknown privacy' => ['{"channels": {"mattermost": {"privacy": "secret"}}}', '"channels.mattermost.privacy" must be "public" or "private"'];
    }

    public function testToEnvVarsCarriesTheWebSearchApiKey(): void
    {
        self::assertSame('tvly-key', $this->config('{"web_search": {"api_key": " tvly-key "}}')->toEnvVars()['ADA_WEB_SEARCH_API_KEY']);
        self::assertSame('', $this->config('{"web_search": {}}')->toEnvVars()['ADA_WEB_SEARCH_API_KEY']);
        self::assertSame('', $this->config('{}')->toEnvVars()['ADA_WEB_SEARCH_API_KEY']);
    }

    #[DataProvider('invalidWebSearchSections')]
    public function testAMalformedWebSearchSectionIsRefused(string $json, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->config($json)->toEnvVars();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidWebSearchSections(): iterable
    {
        yield 'not an object' => ['{"web_search": "tvly-key"}', '"web_search" must be a JSON object'];
        yield 'a list' => ['{"web_search": ["tvly-key"]}', '"web_search" must be a JSON object'];
        yield 'unknown key' => ['{"web_search": {"key": "tvly-key"}}', 'unknown key "web_search.key"'];
        yield 'key not a string' => ['{"web_search": {"api_key": 42}}', '"web_search.api_key" must be a string'];
    }

    public function testToEnvVarsHasNoPlatformKeysWhenNoPlatformIsConfigured(): void
    {
        $env = $this->config('{}')->toEnvVars();

        $platformKeys = array_filter(array_keys($env), static fn (string $key): bool => str_starts_with($key, 'ADA_PLATFORM_'));

        self::assertSame([], array_values($platformKeys));
    }

    public function testToEnvVarsAppliesDefaultsForMissingKeys(): void
    {
        $env = $this->config('{}')->toEnvVars();

        self::assertSame('5', $env['ADA_MEMORY_KEEP_RECENT']);
        self::assertSame('10', $env['ADA_MEMORY_BUFFER_THRESHOLD']);
        self::assertSame('30', $env['ADA_MEMORY_MAX_THEMES']);
        self::assertSame('2', $env['ADA_MEMORY_MIN_FACTS_PER_THEME']);
        self::assertSame('5', $env['ADA_MEMORY_EXTRACTIONS_PER_NIGHT']);
        self::assertSame('30', $env['ADA_MEMORY_ARCHIVE_DAYS']);
        self::assertSame('1500', $env['ADA_MEMORY_SYNTHESIS_CHARS']);
        self::assertSame('0', $env['ADA_MEMORY_DREAM_ENABLED']);
        self::assertSame('7', $env['ADA_MEMORY_DREAM_EVERY_DAYS']);
        self::assertSame('15', $env['ADA_MEMORY_DREAM_CONVERSATIONS']);
        self::assertSame('0.08', $env['ADA_STREAMING_FLUSH_INTERVAL']);
        self::assertSame('8192', $env['ADA_MAX_OUTPUT_TOKENS']);
        self::assertSame('20', $env['ADA_MAX_TOOL_CALLS']);
        self::assertSame('90', $env['ADA_HTTP_TIMEOUT']);
    }

    public function testToEnvVarsCarriesTheMemoryOptionsAsJsonWithADefault(): void
    {
        $custom = $this->config('{"advanced": {"memory": {"options": {"temperature": 0.2, "top_k": 20}}}}')->toEnvVars();
        $default = $this->config('{}')->toEnvVars();

        self::assertSame('{"temperature":0.2,"top_k":20}', $custom['ADA_MEMORY_OPTIONS']);
        self::assertSame('{"temperature":0.1}', $default['ADA_MEMORY_OPTIONS']);
    }

    public function testToEnvVarsCarriesTheArtifactLimitsWithTheirDefaults(): void
    {
        $custom = $this->config('{"advanced": {"artifacts": {"max_content_kb": 64, "max_versions": 5, "max_storage_mb": 20}}}')->toEnvVars();
        $default = $this->config('{}')->toEnvVars();

        self::assertSame(['64', '5', '20'], [$custom['ADA_ARTIFACT_MAX_CONTENT_KB'], $custom['ADA_ARTIFACT_MAX_VERSIONS'], $custom['ADA_STORAGE_MAX_MB']]);
        self::assertSame(['512', '50', '500'], [$default['ADA_ARTIFACT_MAX_CONTENT_KB'], $default['ADA_ARTIFACT_MAX_VERSIONS'], $default['ADA_STORAGE_MAX_MB']]);
    }

    public function testAnArtifactLimitThatWouldRefuseEveryWriteIsAConfigurationError(): void
    {
        $this->expectExceptionMessage('"advanced.artifacts.max_versions" must be a whole number between 1 and 500');

        $this->config('{"advanced": {"artifacts": {"max_versions": 0}}}')->toEnvVars();
    }

    public function testToEnvVarsCarriesTheAttachmentLimitsWithTheirDefaults(): void
    {
        $custom = $this->config('{"advanced": {"attachments": {"max_file_size_mb": 4, "max_per_message": 2, "max_total_mb": 6, "max_extracted_chars": 8000}}}')->toEnvVars();
        $default = $this->config('{}')->toEnvVars();

        self::assertSame(['4', '2', '6', '8000'], [$custom['ADA_ATTACHMENT_MAX_FILE_MB'], $custom['ADA_ATTACHMENT_MAX_PER_MESSAGE'], $custom['ADA_ATTACHMENT_MAX_TOTAL_MB'], $custom['ADA_ATTACHMENT_MAX_TEXT_CHARS']]);
        self::assertSame(['10', '5', '30', '24000'], [$default['ADA_ATTACHMENT_MAX_FILE_MB'], $default['ADA_ATTACHMENT_MAX_PER_MESSAGE'], $default['ADA_ATTACHMENT_MAX_TOTAL_MB'], $default['ADA_ATTACHMENT_MAX_TEXT_CHARS']]);
    }

    public function testToEnvVarsAlwaysReturnsTheTuningKeySet(): void
    {
        $env = $this->config('{}')->toEnvVars();

        foreach ([
            'ADA_MEMORY_KEEP_RECENT', 'ADA_MEMORY_BUFFER_THRESHOLD', 'ADA_MEMORY_MAX_THEMES',
            'ADA_STREAMING_FLUSH_INTERVAL', 'ADA_MAX_OUTPUT_TOKENS', 'ADA_MAX_TOOL_CALLS', 'ADA_HTTP_TIMEOUT',
        ] as $key) {
            self::assertArrayHasKey($key, $env);
        }
    }

    public function testToEnvVarsReadsMaxToolCallsFromAdvanced(): void
    {
        $env = $this->config('{"advanced": {"max_tool_calls": 25}}')->toEnvVars();

        self::assertSame('25', $env['ADA_MAX_TOOL_CALLS']);
    }

    public function testToEnvVarsAppliesDefaultsForTheDeviceKeys(): void
    {
        $env = $this->config('{}')->toEnvVars();

        self::assertSame('60', $env['ADA_DEVICE_CALL_TIMEOUT']);
        self::assertSame('900', $env['ADA_DEVICE_TURN_BUDGET']);
        self::assertSame('45', $env['ADA_DEVICE_ONLINE_GRACE']);
        self::assertSame('60', $env['ADA_DEVICE_MAX_TOOL_CALLS']);
    }

    // one compiled agent serves the chat, the terminal and their sub-tasks: its own limit is the widest
    public function testTheAgentsOwnLimitIsTheWidestOfTheSurfaces(): void
    {
        self::assertSame('60', $this->config('{}')->toEnvVars()['ADA_RUNNER_MAX_TOOL_CALLS']);
        self::assertSame('80', $this->config('{"advanced": {"max_tool_calls": 80}}')->toEnvVars()['ADA_RUNNER_MAX_TOOL_CALLS']);
        self::assertSame('7', $this->config('{"advanced": {"max_tool_calls": 3, "device": {"max_tool_calls": 7, "subtask_tool_calls": 5}}}')->toEnvVars()['ADA_RUNNER_MAX_TOOL_CALLS']);
        // a sub-task runs on the same agent: its budget must fit too
        self::assertSame('90', $this->config('{"advanced": {"device": {"subtask_tool_calls": 90}}}')->toEnvVars()['ADA_RUNNER_MAX_TOOL_CALLS']);
        self::assertSame('30', $this->config('{}')->toEnvVars()['ADA_DEVICE_SUBTASK_TOOL_CALLS']);
    }

    public function testToEnvVarsReadsTheDeviceKeysFromAdvanced(): void
    {
        $env = $this->config('{
            "advanced": {"device": {"call_timeout": 120, "turn_budget": 600, "online_grace": 90}}
        }')->toEnvVars();

        self::assertSame('120', $env['ADA_DEVICE_CALL_TIMEOUT']);
        self::assertSame('600', $env['ADA_DEVICE_TURN_BUDGET']);
        self::assertSame('90', $env['ADA_DEVICE_ONLINE_GRACE']);
    }

    // ──────────────────────────────────────────────────────────────
    //  fromArray / fromJson — robustness
    // ──────────────────────────────────────────────────────────────

    public function testAnEmptyDocumentYieldsDefaults(): void
    {
        $config = AdaConfig::fromArray([]);

        self::assertSame([], $config->agentTiers());
        self::assertSame([], $config->platforms());
        self::assertSame('20', $config->toEnvVars()['ADA_MAX_TOOL_CALLS']);
        self::assertSame('5', $config->toEnvVars()['ADA_MEMORY_KEEP_RECENT']);
        $config->validate();
    }

    public function testFromJsonThrowsOnInvalidJson(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('invalid JSON');

        $this->config('{not valid json');
    }

    public function testFromJsonThrowsOnNonObjectJson(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('must be a JSON object');

        $this->config('"a string"');
    }

    public function testTheDocumentIsKeptAsItWasGiven(): void
    {
        $document = ['platforms' => ['b' => ['base_url' => 'https://b.example', 'api_key' => 'k'], 'a' => ['base_url' => 'https://a.example']]];

        // order included: the order of the tiers is the order of the pickers
        self::assertSame($document, AdaConfig::fromArray($document)->toArray());
    }

    public function testValidateReadsEverySectionAndNamesWhatIsWrong(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('sso.authelia.issuer');

        // nothing reads "sso" until someone signs in: validate() is what catches it at save time
        $this->config('{"sso": {"authelia": {"issuer": 7}}}')->validate();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function wrongLimits(): iterable
    {
        yield 'text where a number goes' => ['{"advanced": {"max_tool_calls": "many"}}', '"advanced.max_tool_calls" must be a whole number'];
        yield 'a fraction where a whole number goes' => ['{"advanced": {"memory": {"keep_recent": 2.5}}}', '"advanced.memory.keep_recent" must be a whole number'];
        yield 'below the floor' => ['{"advanced": {"device": {"call_timeout": 0}}}', '"advanced.device.call_timeout" must be 1 or more'];
        yield 'a list where an object goes' => ['{"advanced": {"attachments": [1, 2]}}', '"advanced.attachments" must be a JSON object'];
    }

    #[DataProvider('wrongLimits')]
    public function testValidateRefusesALimitThatWouldSilentlyFallBackToItsDefault(string $json, string $message): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage($message);

        $this->config($json)->validate();
    }

    public function testValidateAcceptsEveryLimitOfTheTestConfiguration(): void
    {
        $this->config((string) file_get_contents(__DIR__.'/../../../config.test.json'))->validate();
        $this->config('{"advanced": {"http_timeout": 120.5, "streaming_flush_interval": 0, "memory": {"buffer_tokens": 0}}}')->validate();
        $this->addToAssertionCount(1);
    }

    public function testAProviderAddressMustBeHttp(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must be an http(s) address');

        $this->config('{"platforms": {"local": {"base_url": "file:///etc/passwd"}}}')->platforms();
    }

    public function testTheMemoryModelPrivacyAndTheSubtaskTierAreDerivedSettings(): void
    {
        $env = $this->config('{}')->toEnvVars();
        self::assertSame('public', $env['ADA_MEMORY_MODEL_PRIVACY']);
        self::assertSame('', $env['ADA_SUBAGENT_TIER']);

        $env = $this->config('{
            "platforms": {"p": {"base_url": "https://p.example"}},
            "models": {"m": {"platform": "p", "model": "x", "privacy": "private"}},
            "agents": {"fast": {"model": "m", "label": "Fast"}, "deep": {"model": "m", "label": "Deep"}},
            "advanced": {"subagent": {"tier": "deep"}}
        }')->toEnvVars();
        self::assertSame('private', $env['ADA_MEMORY_MODEL_PRIVACY']);
        self::assertSame('deep', $env['ADA_SUBAGENT_TIER']);
    }

    public function testTheDailyCeilingOfTriggeredRunsDefaultsTo24AndIsRead(): void
    {
        self::assertSame('24', $this->config('{}')->toEnvVars()['ADA_TRIGGERS_MAX_RUNS_PER_DAY']);
        self::assertSame('6', $this->config('{"advanced": {"triggers": {"max_runs_per_day": 6}}}')->toEnvVars()['ADA_TRIGGERS_MAX_RUNS_PER_DAY']);
    }

    #[DataProvider('invalidTriggerSections')]
    public function testAnInvalidDailyCeilingIsRefused(string $triggers): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('advanced.triggers');

        $this->config('{"advanced": {"triggers": '.$triggers.'}}')->toEnvVars();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTriggerSections(): iterable
    {
        yield 'zero' => ['{"max_runs_per_day": 0}'];
        yield 'too many' => ['{"max_runs_per_day": 1001}'];
        yield 'not a number' => ['{"max_runs_per_day": "24"}'];
        yield 'not an object' => ['[24]'];
    }

    public function testTheAuditJournalKeepsAYearAndWholeAddressesByDefault(): void
    {
        $env = $this->config('{}')->toEnvVars();

        self::assertSame(['365', '1'], [$env['ADA_AUDIT_RETENTION_DAYS'], $env['ADA_AUDIT_STORE_IP']]);
    }

    public function testTheAuditSettingsAreRead(): void
    {
        $env = $this->config('{"advanced": {"audit": {"retention_days": 30, "store_ip": false}}}')->toEnvVars();

        self::assertSame(['30', '0'], [$env['ADA_AUDIT_RETENTION_DAYS'], $env['ADA_AUDIT_STORE_IP']]);
    }

    #[TestWith(['{"retention_days": 29}', 'between 30 and 3650'])]
    #[TestWith(['{"retention_days": "90"}', 'between 30 and 3650'])]
    #[TestWith(['{"store_ip": "no"}', 'must be true or false'])]
    #[TestWith(['{"keep": 3}', 'unknown key'])]
    #[TestWith(['[1]', 'must be a JSON object'])]
    public function testAnInvalidAuditSectionIsRefused(string $audit, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->config('{"advanced": {"audit": '.$audit.'}}')->toEnvVars();
    }

    public function testNoAutomaticBackupByDefaultAndSevenArchivesKept(): void
    {
        $env = $this->config('{}')->toEnvVars();

        self::assertSame('', $env['ADA_BACKUP_SCHEDULE']);
        self::assertSame('7', $env['ADA_BACKUP_KEEP']);
    }

    public function testTheBackupScheduleAndRetentionAreRead(): void
    {
        $env = $this->config('{"advanced": {"backup": {"schedule": "0 2 * * *", "keep": 14}}}')->toEnvVars();

        self::assertSame('0 2 * * *', $env['ADA_BACKUP_SCHEDULE']);
        self::assertSame('14', $env['ADA_BACKUP_KEEP']);
    }

    #[DataProvider('invalidBackupSections')]
    public function testAnInvalidBackupSectionIsRefused(string $backup, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->config('{"advanced": {"backup": '.$backup.'}}')->toEnvVars();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidBackupSections(): iterable
    {
        yield 'not a cron' => ['{"schedule": "every night"}', 'advanced.backup.schedule'];
        yield 'schedule not a string' => ['{"schedule": 2}', 'advanced.backup.schedule'];
        yield 'keep zero' => ['{"keep": 0}', 'advanced.backup.keep'];
        yield 'keep not a number' => ['{"keep": "7"}', 'advanced.backup.keep'];
        yield 'unknown key' => ['{"every": "day"}', 'advanced.backup.every'];
        yield 'not an object' => ['["0 2 * * *"]', 'advanced.backup'];
    }

    #[TestWith(['{"input": 1}', 'is missing "output"'])]
    #[TestWith(['{"input": -1, "output": 1}', 'must be a number, 0 or more'])]
    #[TestWith(['{"input": 1, "output": 1, "unit": 1}', 'unknown key'])]
    #[TestWith(['3', 'must be a JSON object'])]
    public function testAPriceThatCannotBeAppliedIsRefused(string $price, string $message): void
    {
        $config = AdaConfig::fromJson('{"platforms": {"p": {"base_url": "https://llm.example", "api_key": "k"}}, "models": {"m": {"platform": "p", "model": "x", "price": '.$price.'}}}');

        $this->expectExceptionMessage($message);
        $config->validate();
    }

    #[TestWith(['{"usage": {"currency": "euros"}}', 'advanced.usage.currency'])]
    #[TestWith(['{"usage": {"alert_threshold": 101}}', 'advanced.usage.alert_threshold'])]
    #[TestWith(['{"usage": {"retention_months": 2}}', 'advanced.usage.retention_months'])]
    #[TestWith(['{"usage": {"budget": 1}}', 'unknown key'])]
    #[TestWith(['{"quota": {"default_input": -1}}', 'advanced.quota.default_input'])]
    public function testUsageSettingsOutOfBoundsAreRefused(string $advanced, string $message): void
    {
        $this->expectExceptionMessage($message);

        AdaConfig::fromJson('{"advanced": '.$advanced.'}')->validate();
    }

    public function testUsageSettingsHaveDefaults(): void
    {
        $config = AdaConfig::fromJson('{}');

        self::assertSame(['currency' => 'EUR', 'alert_threshold' => 80, 'retention_months' => 24], $config->usage());
        self::assertSame(['input' => null, 'output' => null], $config->defaultQuota());
        self::assertSame([], $config->modelPrices());
    }
}
