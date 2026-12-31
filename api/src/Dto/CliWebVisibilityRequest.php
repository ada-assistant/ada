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

namespace App\Dto;

/**
 * Payload of `POST /api/cli/conversations/{uuid}/web-visibility`.
 */
final readonly class CliWebVisibilityRequest
{
    public function __construct(
        public bool $visible,
    ) {
    }
}
