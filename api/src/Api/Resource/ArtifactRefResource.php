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

namespace App\Api\Resource;

/**
 * The artifact a step wrote, at the version that step left it: enough to show its card and open it.
 */
final readonly class ArtifactRefResource
{
    public function __construct(
        public string $id,
        public int $version,
        public string $type,
        public string $title,
    ) {
    }

    /**
     * @param array{id: string, version: int, type: string, title: string} $artifact
     */
    public static function of(array $artifact): self
    {
        return new self($artifact['id'], $artifact['version'], $artifact['type'], $artifact['title']);
    }
}
