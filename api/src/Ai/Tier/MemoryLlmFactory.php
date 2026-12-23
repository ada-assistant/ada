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

namespace App\Ai\Tier;

use App\Ai\Platform\ConfiguredPlatforms;
use App\Config\InstanceConfigStore;
use App\Quota\UtilityMeter;
use Psr\Log\LoggerInterface;

/**
 * Builds the memory pipeline's LLM (app.memory_llm) on the model named by "advanced.memory.model",
 * else on the default tier's own. With no tier configured it is built without a model and throws
 * when called, rather than breaking whatever merely depends on it.
 */
final readonly class MemoryLlmFactory
{
    public function __construct(
        private InstanceConfigStore $config,
        private ConfiguredPlatforms $platforms,
        private ?LoggerInterface $logger = null,
        private ?UtilityMeter $meter = null,
    ) {
    }

    public function create(): OneShotLlm
    {
        $model = $this->config->current()->memoryModel();
        if (null === $model) {
            return new OneShotLlm(null, null, [], $this->logger);
        }

        return new OneShotLlm(
            $this->platforms->get($model['platform']),
            $model['model'],
            array_merge($model['options'], self::internalReasoningOptions($model['reasoning'] ?? null)),
            $this->logger,
            $this->meter?->of($model['name']),
        );
    }

    /**
     * The payload of the mode marked "internal": true, or of the default (first declared) one.
     * Memory calls run on a token budget a thinking trace would swallow whole, so the
     * user's own pick never reaches them.
     *
     * @return array<string, mixed>
     */
    public static function internalReasoningOptions(mixed $reasoning): array
    {
        if (!\is_array($reasoning)) {
            return [];
        }

        $default = $first = null;

        foreach ($reasoning as $mode) {
            if (!\is_array($mode) || !\is_array($options = $mode['options'] ?? null)) {
                continue;
            }

            if (true === ($mode['is_internal'] ?? false)) {
                return $options;
            }

            if (true === ($mode['is_default'] ?? false)) {
                $default = $options;
            }

            // no flagged default: the first declared mode stands in
            $first ??= $options;
        }

        return $default ?? $first ?? [];
    }
}
