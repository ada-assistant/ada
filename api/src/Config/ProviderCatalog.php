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

use App\Ai\Platform\Dialect\Dialects;
use App\Enum\ProviderType;
use Symfony\AI\Platform\Capability;

/**
 * What is known of each type of provider before anything is configured: its address, and the chat
 * models its Symfony AI bridge lists. They are suggestions for a "models" entry, never a limit: a
 * model released since is typed by its name.
 */
final readonly class ProviderCatalog
{
    /**
     * @return list<array{type: ProviderType, models: list<array{model: string, vision: bool, tool_disclosure: string|null, reasoning: array<string, array<string, mixed>>}>}>
     */
    public function types(): array
    {
        $types = [];
        foreach (ProviderType::cases() as $type) {
            $dialect = Dialects::of($type);

            $models = [];
            foreach ($dialect->catalog()?->getModels() ?? [] as $name => $model) {
                $can = static fn (Capability $capability): bool => \in_array($capability, $model['capabilities'], true);
                // what chats: the catalogues also list embeddings, speech and image models
                if (!$can(Capability::INPUT_MESSAGES) || !$can(Capability::OUTPUT_TEXT) || $can(Capability::OUTPUT_IMAGE) || $can(Capability::OUTPUT_AUDIO)) {
                    continue;
                }

                $models[] = [
                    'model' => (string) $name,
                    'vision' => $can(Capability::INPUT_IMAGE),
                    'tool_disclosure' => $dialect->toolDisclosure(),
                    'reasoning' => $can(Capability::THINKING) ? $dialect->reasoningPresets((string) $name) : [],
                ];
            }
            usort($models, static fn (array $a, array $b): int => strnatcmp($b['model'], $a['model']));

            $types[] = ['type' => $type, 'models' => $models];
        }

        return $types;
    }
}
