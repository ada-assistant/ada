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

namespace App\Ai\Platform;

use App\Ai\Tier\ConfiguredTiers;
use Symfony\AI\Platform\Bridge\Generic\FallbackModelCatalog;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The one platform the compiled agent talks to: it hands each request to the provider of the
 * tier named in the call options (see App\Ai\TierAgent). This is what lets the tiers be edited
 * while the instance runs: the container knows one agent, the configuration knows the providers.
 *
 * Tagged like a platform of the bundle, so App\Ai\Round\RoundAwarePlatform decorates it.
 */
#[AutoconfigureTag('ai.platform', ['name' => self::NAME])]
final readonly class RoutingPlatform implements PlatformInterface
{
    public const string NAME = 'ada';
    public const string TIER_OPTION = 'ada_tier';

    public function __construct(
        private ConfiguredPlatforms $platforms,
        private ConfiguredTiers $tiers,
    ) {
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $name = $options[self::TIER_OPTION] ?? null;
        // ours alone: a provider would refuse a field it does not know
        unset($options[self::TIER_OPTION]);

        $tier = \is_string($name) ? $this->tiers->get($name) : null;
        if (null === $tier) {
            throw new \RuntimeException(\sprintf('The request names no configured tier ("%s"): the agent must be called through App\\Ai\\AgentFactory.', \is_string($name) ? $name : ''));
        }

        return $this->platforms->get($tier->platform)->invoke($model, $input, $options);
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        // nobody routes on it: the tier names the provider, whose own catalogue resolves the model
        return new FallbackModelCatalog();
    }
}
