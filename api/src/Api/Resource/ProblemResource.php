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
 * The RFC 7807 body every /api error carries; `violations` only on a 422.
 */
final readonly class ProblemResource
{
    /**
     * @param list<array{propertyPath: string, title: string, template: string, parameters: array<string, string>}>|null $violations
     */
    public function __construct(
        public string $type,
        public string $title,
        public int $status,
        public string $detail,
        public string $code,
        public ?array $violations = null,
    ) {
    }
}
