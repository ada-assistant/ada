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

namespace App\Ai\Debug;

/**
 * What one turn costs before the user has typed anything: the assembled system message,
 * broken down per section, plus the tools[] payload the same request carries.
 *
 * @phpstan-type ToolBudget array{name: string, total: int, description: int, schema: int,
 *   params: int, param_descriptions: int, prose: int}
 */
final readonly class PromptBudgetReport
{
    /**
     * @param array<string, int> $systemSections top-level heading => characters, in assembled order
     * @param string             $toolsPayload   the normalized tools[] JSON, exactly as sent
     * @param list<ToolBudget>   $tools          heaviest first
     */
    public function __construct(
        public string $tier,
        public string $model,
        public string $systemPrompt,
        public array $systemSections,
        public int $systemChars,
        public string $toolsPayload,
        public array $tools,
    ) {
    }

    public function totalChars(): int
    {
        return $this->systemChars + $this->toolsChars();
    }

    public function toolsChars(): int
    {
        return mb_strlen($this->toolsPayload);
    }

    public function toolCount(): int
    {
        return \count($this->tools);
    }

    /**
     * Tool text a human wrote — descriptions and @param docblocks — as opposed to the JSON
     * scaffolding around it. The only part of the payload a rewrite can actually shrink.
     */
    public function toolProseChars(): int
    {
        return array_sum(array_column($this->tools, 'prose'));
    }

    public function sectionChars(string $heading): int
    {
        return $this->systemSections[$heading] ?? 0;
    }
}
