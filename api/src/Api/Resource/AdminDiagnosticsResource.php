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

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

final readonly class AdminDiagnosticsResource
{
    /**
     * @param list<AdminDiagnosticFindingResource> $findings
     * @param list<string>                         $models   the text models that can be tried
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: AdminDiagnosticFindingResource::class)))]
        public array $findings,
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string'))]
        public array $models,
        public int $push_subscriptions,
    ) {
    }
}
