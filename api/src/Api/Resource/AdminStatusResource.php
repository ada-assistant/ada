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

final readonly class AdminStatusResource
{
    /**
     * @param list<AdminStatusCheckResource>   $checks
     * @param list<AdminStatusProcessResource> $processes
     * @param list<AdminStatusQueueResource>   $queues
     * @param list<AdminStatusJobResource>     $jobs
     */
    public function __construct(
        public bool $ok,
        public string $version,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: AdminStatusCheckResource::class)))]
        public array $checks,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: AdminStatusProcessResource::class)))]
        public array $processes,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: AdminStatusQueueResource::class)))]
        public array $queues,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: AdminStatusJobResource::class)))]
        public array $jobs,
        public int $late_tasks,
    ) {
    }
}
