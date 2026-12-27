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

namespace App\Tests\Ai\Round;

use App\Ai\Round\Round;
use App\Ai\Round\ToolSchemaRoundProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Contract\Normalizer\ToolNormalizer;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class ToolSchemaRoundProcessorTest extends TestCase
{
    /**
     * @param array<mixed>|null $parameters
     */
    #[DataProvider('schemas')]
    public function testTheSchemaLeavesAsAProviderAcceptsIt(?array $parameters, string $expected): void
    {
        $round = $this->round($parameters);

        (new ToolSchemaRoundProcessor())->process($round);

        $sent = (new ToolNormalizer())->normalize($this->tool($round));
        self::assertSame($expected, json_encode($sent['function']['parameters'] ?? null, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return iterable<string, array{array<mixed>|null, string}>
     */
    public static function schemas(): iterable
    {
        yield 'a tool without arguments' => [null, '{"type":"object"}'];
        yield 'a remote tool that announced no schema' => [[], '{"type":"object"}'];
        yield 'a remote tool without arguments' => [
            ['type' => 'object', 'properties' => [], 'additionalProperties' => false],
            '{"type":"object","additionalProperties":false}',
        ];
        yield 'nothing but an empty map' => [['properties' => []], '{"type":"object"}'];
        yield 'an argument of any type' => [
            ['type' => 'object', 'properties' => ['value' => [], 'filter' => ['type' => 'object', 'properties' => []]], 'required' => ['value']],
            '{"type":"object","properties":{"value":{},"filter":{"type":"object"}},"required":["value"]}',
        ];
        yield 'empty schemas inside keywords' => [
            ['type' => 'object', 'properties' => [
                'rows' => ['type' => 'array', 'items' => []],
                'pair' => ['type' => 'array', 'items' => [['type' => 'string'], []]],
                'either' => ['anyOf' => [['$ref' => '#/$defs/Sort'], []]],
                'extra' => ['type' => 'object', 'additionalProperties' => []],
            ], '$defs' => ['Sort' => ['type' => 'string', 'enum' => ['asc', 'desc']]]],
            '{"type":"object","properties":{"rows":{"type":"array","items":{}},"pair":{"type":"array","items":[{"type":"string"},{}]},'
            .'"either":{"anyOf":[{"$ref":"#/$defs/Sort"},{}]},"extra":{"type":"object","additionalProperties":{}}},'
            .'"$defs":{"Sort":{"type":"string","enum":["asc","desc"]}}}',
        ];
        yield 'what is a list stays one' => [
            ['type' => 'object', 'properties' => ['properties' => ['type' => 'array', 'default' => [], 'enum' => []]], 'required' => []],
            '{"type":"object","properties":{"properties":{"type":"array","default":[],"enum":[]}},"required":[]}',
        ];
    }

    public function testAWellFormedToolIsKeptAsItIs(): void
    {
        $round = $this->round(['type' => 'object', 'properties' => ['query' => ['type' => 'string']], 'required' => ['query']]);
        $tool = $this->tool($round);

        (new ToolSchemaRoundProcessor())->process($round);

        self::assertSame($tool, $this->tool($round));
    }

    public function testTheRewrittenToolKeepsItsNameDescriptionAndMetadata(): void
    {
        $round = $this->round(['type' => 'object', 'properties' => []]);

        (new ToolSchemaRoundProcessor())->process($round);

        $tool = $this->tool($round);
        self::assertSame(['tool', 'Does it', ['ada' => 'kept'], 'run'], [$tool->getName(), $tool->getDescription(), $tool->getMetadata(), $tool->getReference()->getMethod()]);
    }

    public function testARoundWithoutToolsIsLeftAlone(): void
    {
        $round = new Round('m', new MessageBag(), ['temperature' => 0.3]);

        (new ToolSchemaRoundProcessor())->process($round);

        self::assertSame(['temperature' => 0.3], $round->getOptions());
    }

    /**
     * @param array<mixed>|null $parameters
     */
    private function round(?array $parameters): Round
    {
        return new Round('m', new MessageBag(), [
            'tools' => [new Tool(new ExecutionReference('Acme\\Tool', 'run'), 'tool', 'Does it', $parameters, ['ada' => 'kept'])],
        ]);
    }

    private function tool(Round $round): Tool
    {
        /** @var list<Tool> $tools */
        $tools = $round->getOptions()['tools'];

        return $tools[0];
    }
}
