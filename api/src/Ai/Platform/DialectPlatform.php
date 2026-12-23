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

use App\Ai\Platform\Dialect\ProviderDialect;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;

/**
 * A provider's platform, told the application's options in its own words: the last step before the
 * bridge, so everything upstream (tiers, round processors, internal tasks) keeps one vocabulary.
 */
final readonly class DialectPlatform implements PlatformInterface
{
    public function __construct(
        private PlatformInterface $platform,
        private ProviderDialect $dialect,
    ) {
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        return $this->platform->invoke($model, $input, $this->dialect->adaptOptions($model instanceof Model ? $model->getName() : $model, $options));
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->platform->getModelCatalog();
    }
}
