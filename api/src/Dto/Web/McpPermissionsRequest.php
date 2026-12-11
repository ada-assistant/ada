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

namespace App\Dto\Web;

use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Payload of `PUT /api/web/connectors/{id}/permissions`: what the model may do with each tool of a
 * connector. A decision is `allow`, `ask_user` or `deny`; everything left out is unchanged.
 */
final readonly class McpPermissionsRequest
{
    private const array DECISIONS = ['allow', 'ask_user', 'deny'];

    /**
     * @param array<string, string>|null $tools           raw tool name => decision
     * @param string|null                $readOnlyDefault applies to read-only tools with no choice of their own
     * @param string|null                $writeDefault    same, for the others (including new tools found by a refresh)
     */
    public function __construct(
        #[Assert\All(new Assert\Choice(choices: self::DECISIONS))]
        public ?array $tools = null,
        #[SerializedName('read_only_default')]
        #[Assert\Choice(choices: self::DECISIONS)]
        public ?string $readOnlyDefault = null,
        #[SerializedName('write_default')]
        #[Assert\Choice(choices: self::DECISIONS)]
        public ?string $writeDefault = null,
    ) {
    }
}
