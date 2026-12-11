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

namespace App\Command;

use App\Ai\Debug\PromptBudgetReporter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ada:debug:prompt',
    description: 'Measure the fixed per-turn prompt overhead: system message and tools[] payload',
)]
final readonly class DebugPromptCommand
{
    public function __construct(
        private PromptBudgetReporter $reporter,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        OutputInterface $output,
        #[Option(description: 'Agent tier to measure (defaults to the configured default tier)')] ?string $tier = null,
        #[Option(description: 'Break the tools[] payload down per tool, heaviest prose first')] bool $tools = false,
        #[Option(description: 'Emit a prefill-only chat-completion body instead of the report')] bool $json = false,
    ): int {
        if ($json) {
            // raw stdout: this is meant to be piped into curl, so no styling and no trailing note
            $output->writeln($this->reporter->requestBody($tier), OutputInterface::OUTPUT_RAW);

            return Command::SUCCESS;
        }

        $report = $this->reporter->report($tier);

        $io->title(\sprintf('Prompt budget — tier "%s" (%s)', $report->tier, $report->model));

        $rows = [];
        foreach ($report->systemSections as $heading => $chars) {
            $rows[] = [$heading, $chars, $this->reporter->tokens($chars)];
        }
        $rows[] = new TableSeparator();
        $rows[] = [\sprintf('tools[] (%d tools)', $report->toolCount()), $report->toolsChars(), $this->reporter->tokens($report->toolsChars())];
        $rows[] = new TableSeparator();
        $rows[] = ['<info>Fixed per-turn overhead</info>', \sprintf('<info>%d</info>', $report->totalChars()), \sprintf('<info>%d</info>', $this->reporter->tokens($report->totalChars()))];

        $io->table(['Block', 'Chars', '~Tokens'], $rows);

        $io->writeln(\sprintf(
            ' Tool prose (descriptions + @param): <comment>%d</comment> chars, %d%% of the tools[] payload.',
            $report->toolProseChars(),
            $report->toolsChars() > 0 ? (int) round(100 * $report->toolProseChars() / $report->toolsChars()) : 0,
        ));
        $io->newLine();

        if ($tools) {
            $io->section('Per tool, heaviest prose first');
            $io->table(
                ['Tool', 'Total', 'Desc', 'Schema', '#Params', 'ParamDesc', 'Prose'],
                array_map(static fn (array $t): array => [
                    $t['name'], $t['total'], $t['description'], $t['schema'], $t['params'], $t['param_descriptions'], $t['prose'],
                ], $report->tools),
            );
        }

        return Command::SUCCESS;
    }
}
