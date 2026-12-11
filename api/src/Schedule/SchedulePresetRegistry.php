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

namespace App\Schedule;

use App\Tool\Support\SetupAwareToolRegistry;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class SchedulePresetRegistry
{
    /** @var array<string, SchedulePreset> */
    private array $byId = [];

    /**
     * @param iterable<SchedulePresetProviderInterface> $providers
     */
    public function __construct(
        #[AutowireIterator('app.schedule_preset_provider')]
        iterable $providers,
        private readonly SetupAwareToolRegistry $setupAwareToolRegistry,
    ) {
        foreach ($providers as $provider) {
            foreach ($provider->presets() as $preset) {
                $this->byId[$preset->id] = $preset;
            }
        }
    }

    /**
     * Presets to list in the catalog: hides one whose requiresSetupKey isn't set up yet.
     *
     * @return list<SchedulePreset>
     */
    public function available(): array
    {
        return array_values(array_filter(
            $this->byId,
            fn (SchedulePreset $preset): bool => null === $preset->requiresSetupKey
                || $this->setupAwareToolRegistry->isSkillSetUp($preset->requiresSetupKey),
        ));
    }
}
