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

use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;

/**
 * A bridge's catalogue that also answers for a name it does not list, as a chat model of that bridge:
 * a provider releases models faster than the package that names them.
 */
final readonly class PermissiveModelCatalog implements ModelCatalogInterface
{
    /**
     * @param class-string<Model> $chatClass
     */
    public function __construct(
        private ModelCatalogInterface $known,
        private string $chatClass,
    ) {
    }

    public function getModel(string $modelName): Model
    {
        try {
            return $this->known->getModel($modelName);
        } catch (ModelNotFoundException) {
            return new ($this->chatClass)($modelName, Capability::cases());
        }
    }

    public function getModels(): array
    {
        return $this->known->getModels();
    }
}
