<?php

declare(strict_types=1);

namespace Ada\Cli\Diagnostics;

use Symfony\Component\Console\Style\SymfonyStyle;

final readonly class DoctorReport
{
    /**
     * @param list<array{label: string, healthy: bool}> $checks
     * @param list<string>                              $notes
     */
    public function __construct(
        public string $title,
        public array $checks,
        public array $notes,
    ) {
    }

    public function isHealthy(): bool
    {
        foreach ($this->checks as $check) {
            if (!$check['healthy']) {
                return false;
            }
        }

        return true;
    }

    public function printTo(SymfonyStyle $io): void
    {
        $io->title($this->title);

        foreach ($this->checks as $check) {
            $io->writeln(($check['healthy'] ? '<fg=green>✓</>' : '<fg=red>✗</>').' '.$check['label']);
        }

        foreach ($this->notes as $note) {
            $io->text($note);
        }
    }

    public function toMarkdown(): string
    {
        $lines = array_map(
            static fn (array $check): string => \sprintf('- %s %s', $check['healthy'] ? '✓' : '✗', $check['label']),
            $this->checks,
        );

        return '**'.$this->title."**\n\n".implode("\n", $lines).([] === $this->notes ? '' : "\n\n".implode("\n\n", $this->notes));
    }
}
