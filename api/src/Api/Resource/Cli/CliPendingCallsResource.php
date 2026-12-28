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

 namespace App\Api\Resource\Cli;

final readonly class CliPendingCallsResource
{
    /**
     * @param list<array<string, mixed>> $calls the JSON-RPC requests, as they were published
     */
    public function __construct(
        public array $calls,
    ) {
    }
}
