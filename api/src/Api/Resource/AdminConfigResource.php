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

use OpenApi\Attributes as OA;

/**
 * The configuration of the instance as the administration edits it. No secret is in `document`:
 * `secrets` names those that are set, by their path ("platforms.mistral.api_key").
 */
final readonly class AdminConfigResource
{
    /**
     * @param array<string, mixed>|\stdClass $document
     * @param list<string>                   $secrets
     */
    public function __construct(
        // echoed in a save: it is refused when someone else saved in the meantime
        public int $revision,
        #[OA\Property(type: 'object', additionalProperties: true)]
        public array|\stdClass $document,
        public array $secrets,
        public AdminConfigReportResource $report,
    ) {
    }
}
