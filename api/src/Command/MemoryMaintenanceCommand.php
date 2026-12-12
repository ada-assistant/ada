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

use App\Entity\Conversation;
use App\Entity\User;
use App\Memory\Extraction;
use App\Memory\LabelledFact;
use App\Memory\MemoryMaintenanceRunner;
use App\Repository\UserRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ada:memory:maintenance',
    description: 'Extract new souvenirs from recent conversations into each user\'s memory box',
)]
final readonly class MemoryMaintenanceCommand
{
    public function __construct(
        private MemoryMaintenanceRunner $runner,
        private UserRepository $userRepository,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Run the extraction and print the report without writing anything')]
        bool $dryRun = false,
        #[Option(description: 'Restrict the pass to one owner, by email address')]
        ?string $owner = null,
        #[Option(description: 'Extraction calls allowed per user for this pass (default: the nightly cap), to drain a backlog')]
        ?int $maxCalls = null,
        #[Option(description: 'Read the whole history again: forget what was already mined (existing themes keep deduplicating); with --dry-run, replay it without writing anything')]
        bool $full = false,
        #[Option(description: 'Keep going, batch after batch (--max-calls conversations each), until every conversation was read; theme summaries are written once, at the end')]
        bool $untilDone = false,
        #[Option(description: 'With --until-done: seconds to wait between two batches, to spare a small server')]
        int $pause = 0,
        #[Option(description: 'Only rewrite every theme summary, stale or not (after a change to their wording); nothing is extracted or filed')]
        bool $resummarize = false,
        #[Option(description: 'Repair the themes: facts filed under another subject move out, every subject is asked again (spellings that disagreed), recurring subjects get their theme; nothing is extracted')]
        bool $relabel = false,
        #[Option(description: 'Deduplicate the whole account: the same fact twice, related facts brought into one theme, repeating facts rewritten into fewer (everything removed is archived and can be restored); with --dry-run, print the plan and write nothing')]
        bool $dedupe = false,
        #[Option(description: 'Alias of --dedupe')]
        bool $condense = false,
    ): int {
        $dedupe = $dedupe || $condense;

        if ($resummarize && ($dryRun || $full || $untilDone)) {
            $io->error('--resummarize only rewrites the theme summaries: it cannot be combined with --dry-run, --full or --until-done.');

            return Command::FAILURE;
        }

        if (($relabel || $dedupe) && ($resummarize || $full || $untilDone)) {
            $io->error('--relabel and --dedupe only repair the themes: they cannot be combined with --resummarize, --full or --until-done.');

            return Command::FAILURE;
        }

        if ($relabel && $dryRun) {
            $io->error('--relabel writes as it goes: only --dedupe can be a dry run.');

            return Command::FAILURE;
        }

        if (null !== $maxCalls && $maxCalls < 1) {
            $io->error('--max-calls must be at least 1.');

            return Command::FAILURE;
        }

        if ($untilDone && $dryRun) {
            $io->error('--until-done relies on what a pass marks as read, which a dry run never writes: drop --dry-run or --until-done.');

            return Command::FAILURE;
        }

        if ($pause < 0) {
            $io->error('--pause cannot be negative.');

            return Command::FAILURE;
        }

        $user = null;

        if (null !== $owner) {
            $user = $this->userRepository->findOneByEmail($owner);

            if (null === $user) {
                $io->error(\sprintf('No user found with email "%s".', $owner));

                return Command::FAILURE;
            }
        }

        if ($relabel || $dedupe) {
            $done = $this->runner->regroup($user, $relabel, $dedupe, $dryRun);

            if ($dryRun) {
                $this->printPlan($io, $done['plan']);
                $io->success(\sprintf('Dry run: %d fact(s) would be archived, %d LLM call(s); nothing was written.', $done['archived'], $done['calls']));

                return Command::SUCCESS;
            }

            $io->success(\sprintf('%d theme(s) created, %d fact(s) archived, %d moved, %d LLM call(s), %d theme summar%s rewritten.', $done['themes'], $done['archived'], $done['moved'], $done['calls'], $done['summaries'], 1 === $done['summaries'] ? 'y' : 'ies'));

            return Command::SUCCESS;
        }

        if ($resummarize) {
            $written = $this->runner->summarize($user, true);
            $io->success(\sprintf('%d theme summar%s rewritten.', $written, 1 === $written ? 'y' : 'ies'));

            return Command::SUCCESS;
        }

        if ($dryRun) {
            $io->note('Dry run: the LLM is called so you can see what would be extracted, but nothing is written.');
        }

        $report = $untilDone
            ? $this->drain($io, $user, $maxCalls, $full, $pause)
            : $this->runner->run($user, $dryRun, $dryRun ? self::factPrinter($io) : null, $maxCalls, $full);

        $this->printReport($io, $report);

        $io->success($dryRun ? 'Dry run complete; nothing was written.' : 'Memory maintenance complete.');

        return Command::SUCCESS;
    }

    /**
     * @param list<array{theme: string, reason: string, content: string, replaced_by: string|null}> $plan
     */
    private function printPlan(SymfonyStyle $io, array $plan): void
    {
        if ([] === $plan) {
            $io->writeln('Nothing would be archived.');

            return;
        }

        $themes = [];

        foreach ($plan as $row) {
            $themes[$row['theme']][] = $row;
        }

        foreach ($themes as $theme => $rows) {
            $io->section((string) $theme);

            foreach ($rows as $row) {
                $io->writeln(\sprintf('  [%s] %s', $row['reason'], $row['content']));

                if (null !== $row['replaced_by']) {
                    $io->writeln(\sprintf('      → %s', $row['replaced_by']));
                }
            }
        }
    }

    /**
     * Batches until nothing is left to read, for a backlog (after ada:memory:reset). Each batch files
     * its facts into themes, so they build up as the history is read; the summaries are written once
     * at the end, because the same themes would otherwise be summarised again after every batch.
     * Ctrl+C is honoured between two batches.
     *
     * @return array{users: int, conversations: int, skipped: int, calls: int, memories: int, dropped: int, filed: int, themes: int, filing_calls: int, summaries: int}
     */
    private function drain(SymfonyStyle $io, ?User $user, ?int $maxCalls, bool $full, int $pause): array
    {
        // a holder rather than a by-reference flag: the handler runs outside the control flow
        /** @var \ArrayObject<string, bool> $signal */
        $signal = new \ArrayObject(['interrupted' => false]);

        if (\function_exists('pcntl_async_signals') && \function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(\SIGINT, static function () use ($signal): void {
                $signal['interrupted'] = true;
            });
        }

        $total = ['users' => 0, 'conversations' => 0, 'skipped' => 0, 'calls' => 0, 'memories' => 0, 'dropped' => 0, 'filed' => 0, 'themes' => 0, 'filing_calls' => 0, 'summaries' => 0];
        $batch = 0;

        do {
            ++$batch;
            $report = $this->runner->run($user, false, null, $maxCalls, $full && 1 === $batch, false);

            foreach ($report as $key => $value) {
                $total[$key] = 'users' === $key ? $value : $total[$key] + $value;
            }

            $io->writeln(\sprintf(
                'Batch %d: %d conversation(s) read, %d souvenir(s) extracted, %d filed, %d theme(s) created.',
                $batch,
                $report['conversations'],
                $report['memories'],
                $report['filed'],
                $report['themes'],
            ));

            $more = $report['conversations'] > 0 && !self::wasInterrupted($signal);

            if ($more && $pause > 0) {
                sleep($pause);
                $more = !self::wasInterrupted($signal);
            }
        } while ($more);

        if (self::wasInterrupted($signal)) {
            $io->warning('Interrupted: run it again to continue where it stopped. The summaries are left for the next pass.');

            return $total;
        }

        $io->writeln('Writing the theme summaries…');
        $total['summaries'] = $this->runner->summarize($user);

        return $total;
    }

    /**
     * @param \ArrayObject<string, bool> $signal
     *
     * @phpstan-impure
     */
    private static function wasInterrupted(\ArrayObject $signal): bool
    {
        return $signal['interrupted'];
    }

    /**
     * @param array{users: int, conversations: int, skipped: int, calls: int, memories: int, dropped: int, filed: int, themes: int, filing_calls: int, summaries: int} $report
     */
    private function printReport(SymfonyStyle $io, array $report): void
    {
        $io->table(['Metric', 'Count'], [
            ['Users processed', (string) $report['users']],
            ['Conversations consolidated', (string) $report['conversations']],
            ['Conversations skipped (too little new content)', (string) $report['skipped']],
            ['LLM extraction calls', (string) $report['calls']],
            ['Souvenirs created', (string) $report['memories']],
            ['Facts dropped by the filters', (string) $report['dropped']],
            ['Souvenirs filed into themes', (string) $report['filed']],
            ['Themes created', (string) $report['themes']],
            ['LLM filing and comparison calls', (string) $report['filing_calls']],
            ['Theme summaries written', (string) $report['summaries']],
        ]);
    }

    /**
     * Grouped by conversation, because that is the unit of extraction: a fact that looks fine in a
     * flat list is often obviously wrong once you see which exchange produced it. The counters
     * above cannot tell a good souvenir from a factually true but worthless one, and that is the
     * only failure mode worth tuning for — so this is what makes the prompt iterable.
     */
    private static function factPrinter(SymfonyStyle $io): \Closure
    {
        return
            static function (Conversation $conversation, ?Extraction $extraction) use ($io): void {
                $io->section(\sprintf(
                    '%s — %s',
                    $conversation->getOwner()?->getEmail() ?? 'unknown owner',
                    $conversation->getTitle() ?? $conversation->getUuid()->toRfc4122(),
                ));

                if (null === $extraction) {
                    $io->text('<error>Extraction broke down — nothing written, watermark left in place.</error>');

                    return;
                }

                $format = static fn (LabelledFact $f): string => null === $f->topic ? $f->content : \sprintf('[%s] %s', $f->topic, $f->content);

                if ($extraction->none) {
                    $io->text(null === $extraction->reason
                        ? '<comment>The model listed no fact.</comment>'
                        : \sprintf('<comment>The model listed no fact:</comment> %s', $extraction->reason));
                } elseif ([] === $extraction->facts && [] === $extraction->dropped) {
                    $io->text('<comment>No new fact.</comment>');
                }

                if ([] !== $extraction->facts) {
                    $io->listing(array_map($format, $extraction->facts));
                }

                if ([] !== $extraction->dropped) {
                    $io->text('<comment>Dropped by the filters:</comment>');
                    $io->listing(array_map(
                        static fn (array $d): string => \sprintf('(%s) %s', $d['reason'], $format($d['fact'])),
                        $extraction->dropped,
                    ));
                }

                if ($io->isVerbose()) {
                    $io->text('Raw answer:');
                    $io->block($extraction->raw, null, 'fg=gray', '  ');
                }
            };
    }
}
