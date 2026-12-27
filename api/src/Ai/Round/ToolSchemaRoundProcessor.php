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

namespace App\Ai\Round;

use App\Ai\Round\Attribute\AsRoundProcessor;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Makes every tool schema one a strict provider accepts. A schema that came through PHP arrays has
 * lost the difference between `{}` and `[]`: a connector's tool without arguments announces
 * `"properties": {}`, which would leave as `"properties": []` (Mistral: 400, invalid tool schema),
 * and a tool with no schema at all would leave without `parameters` (Mistral: 422).
 *
 * An empty map of schemas is dropped, which says the same; an empty schema where one is required
 * is an object again. The result depends on the schema alone, so the tool block stays byte-identical.
 *
 * Priority -68: after every gate, so only what is announced is rewritten, and before the context
 * budget and the fingerprint, which measure what leaves.
 */
#[AsRoundProcessor(priority: -68)]
final readonly class ToolSchemaRoundProcessor implements RoundProcessorInterface
{
    private const array EMPTY_SCHEMA = ['type' => 'object'];

    private const array SCHEMA_MAPS = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'];

    private const array SCHEMAS = [
        'items', 'additionalProperties', 'unevaluatedProperties', 'unevaluatedItems', 'contains', 'propertyNames', 'not', 'if', 'then', 'else',
    ];

    private const array SCHEMA_LISTS = ['anyOf', 'oneOf', 'allOf', 'prefixItems'];

    public function process(Round $round): void
    {
        $options = $round->getOptions();
        $tools = $options['tools'] ?? null;
        if (!\is_array($tools) || [] === $tools) {
            return;
        }

        $options['tools'] = array_map(self::wellFormed(...), $tools);
        $round->setOptions($options);
    }

    private static function wellFormed(Tool $tool): Tool
    {
        $parameters = $tool->getParameters();
        $schema = self::schema($parameters ?? []) ?: self::EMPTY_SCHEMA;
        if ($schema === $parameters) {
            return $tool;
        }

        return new Tool($tool->getReference(), $tool->getName(), $tool->getDescription(), $schema, $tool->getMetadata());
    }

    /**
     * @param array<mixed> $schema
     *
     * @return array<mixed>
     */
    private static function schema(array $schema): array
    {
        foreach ($schema as $keyword => $value) {
            if (!\is_array($value)) {
                continue;
            }

            if (\in_array($keyword, self::SCHEMA_MAPS, true)) {
                if ([] === $value) {
                    unset($schema[$keyword]);
                } else {
                    $schema[$keyword] = array_map(self::nested(...), $value);
                }
            } elseif (\in_array($keyword, self::SCHEMA_LISTS, true)) {
                $schema[$keyword] = array_map(self::nested(...), $value);
            } elseif (\in_array($keyword, self::SCHEMAS, true)) {
                // draft-07 `items` may be a list of schemas, one per position
                $schema[$keyword] = [] !== $value && array_is_list($value) ? array_map(self::nested(...), $value) : self::nested($value);
            }
        }

        return $schema;
    }

    private static function nested(mixed $schema): mixed
    {
        if (!\is_array($schema)) {
            return $schema;
        }

        return self::schema($schema) ?: new \stdClass();
    }
}
