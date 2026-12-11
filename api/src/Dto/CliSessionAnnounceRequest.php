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
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Payload of `POST /api/cli/session`: the CLI's own `tools/list` result, announced directly — no
 * network round-trip is made to fetch it (see App\Mcp\McpSnapshotBuilder, which validates and
 * normalizes $tools).
 *
 * Every tool's `name`/`title`/`inputSchema` is validated here, structurally, before it ever
 * reaches App\Mcp\McpSnapshotBuilder or App\Mcp\McpCatalog — the whole payload is device-supplied
 * (App\Controller\Api\CliSessionController::toRawTool() reads `name` with no existence check of
 * its own), so an empty or non-string name, or a pathologically large `inputSchema`, must be
 * rejected as a 422 rather than reached defensively downstream. `title`/`description` still allow
 * `null` (App\Mcp\McpSnapshotBuilder's own shape), which is why every field constraint below is
 * wrapped in Optional rather than required outright — Symfony's constraint validators already
 * treat `null` as "nothing to validate" for every constraint but NotNull/NotBlank.
 */
final readonly class CliSessionAnnounceRequest
{
    // the CLI ships a handful of local tools (fs_*, shell_*, system_info) — 64 is generous headroom for a future addition without being large enough to
    // usefully flood the prompt or the database column
    private const int MAX_TOOLS = 64;
    private const int MAX_INPUT_SCHEMA_BYTES = 16_384;

    public function __construct(
        /** @var list<array{name: string, title: ?string, description: ?string, inputSchema: array<string, mixed>, annotations?: array{readOnlyHint?: bool}}> */
        #[Assert\NotNull]
        #[Assert\Count(max: self::MAX_TOOLS)]
        #[Assert\All([
            new Assert\Collection(
                fields: [
                    'name' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Length(max: 48), new Assert\Regex('/^[a-zA-Z0-9_-]+$/')],
                    'title' => new Assert\Optional([new Assert\Type('string'), new Assert\Length(max: 200)]),
                    'description' => new Assert\Optional([new Assert\Type('string'), new Assert\Length(max: 4000)]),
                    'inputSchema' => [new Assert\Type('array'), new Assert\Callback([self::class, 'validateInputSchemaSize'])],
                    'annotations' => new Assert\Optional([new Assert\Type('array')]),
                ],
                allowExtraFields: false,
                allowMissingFields: true,
            ),
        ])]
        public array $tools,
        #[Assert\NotBlank]
        #[Assert\Length(max: 20)]
        #[SerializedName('cli_version')]
        public string $cliVersion,
        #[Assert\NotBlank]
        #[Assert\Length(max: 30)]
        public string $platform,
    ) {
    }

    public static function validateInputSchemaSize(mixed $value, ExecutionContextInterface $context): void
    {
        if (!\is_array($value)) {
            return; // the sibling Type('array') constraint already reports this
        }

        $encoded = json_encode($value);
        if (false !== $encoded && \strlen($encoded) > self::MAX_INPUT_SCHEMA_BYTES) {
            $context->buildViolation(\sprintf('This tool\'s input schema must not exceed %d bytes once encoded.', self::MAX_INPUT_SCHEMA_BYTES))
                ->addViolation();
        }
    }
}
