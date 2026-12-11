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

namespace App\Ai\Round\Attribute;

// registered for autoconfiguration by App\DependencyInjection\AdaExtension::load(), mirroring
// how symfony/ai-bundle registers #[AsInputProcessor] — tags 'app.ai.round_processor', read back
// by RoundAwarePlatform via #[AutowireIterator], sorted by $priority like the vendor tag is.
#[\Attribute(\Attribute::TARGET_CLASS)]
final class AsRoundProcessor
{
    public function __construct(
        public readonly int $priority = 0,
    ) {
    }
}
