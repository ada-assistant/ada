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

use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Payload of `POST /api/cli/conversations`: a first message plus the agent definition the CLI owns.
 */
final readonly class CliStartRequest
{
    // bounds what a leaked device token can park in the database and re-send to the model on every
    // turn; the CLI's own context reader caps well below
    public const int MAX_PROMPT_LENGTH = 20_000;
    public const int MAX_CONTEXT_LENGTH = 40_000;

    public function __construct(
        #[Assert\Length(max: CliMessageRequest::MAX_MESSAGE_LENGTH)]
        public string $message = '',
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: self::MAX_PROMPT_LENGTH)]
        public string $prompt = '',
        // the shorter variant, stored instead when the conversation's tier reads a compact prompt
        #[Assert\Length(max: self::MAX_PROMPT_LENGTH)]
        #[SerializedName('prompt_compact')]
        public ?string $promptCompact = null,
        #[Assert\Length(max: self::MAX_CONTEXT_LENGTH)]
        public ?string $context = null,
        public ?string $tier = null,
        #[Assert\Length(max: 255)]
        public ?string $reasoning = null,
        // a SHA-256 of the folder the terminal works in: the path itself stays on the device
        #[Assert\Regex('/^[a-f0-9]{64}$/')]
        public ?string $workspace = null,
    ) {
    }
}
