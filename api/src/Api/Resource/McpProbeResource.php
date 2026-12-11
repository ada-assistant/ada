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
 * What an MCP endpoint asks for, detected before saving. `registration` is how OAuth clients can be
 * obtained from its authorization server: `dynamic` (registered on the fly) or `manual`.
 */
final readonly class McpProbeResource
{
    /**
     * @param 'oauth'|'none'          $auth
     * @param 'dynamic'|'manual'|null $registration
     */
    public function __construct(public string $auth, public ?string $registration)
    {
    }
}
