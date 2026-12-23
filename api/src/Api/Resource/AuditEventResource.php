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

use Symfony\Component\Serializer\Attribute\SerializedName;

final readonly class AuditEventResource
{
    /**
     * @param string                    $label   the action, in the reader's language
     * @param list<AuditDetailResource> $details
     */
    public function __construct(
        public int $id,
        #[SerializedName('occurred_at')]
        public string $occurredAt,
        public string $action,
        public string $label,
        public bool $success,
        public ?string $actor,
        public ?string $subject,
        public ?string $target,
        public string $origin,
        public ?string $ip,
        public ?string $browser,
        public array $details,
    ) {
    }
}
