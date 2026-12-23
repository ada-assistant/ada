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

namespace App\Audit;

use App\Entity\AuditEvent;
use App\Repository\AuditEventRepository;
use App\Repository\AuditFilter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The journal as a spreadsheet file.
 */
final readonly class AuditCsv
{
    public const int MAX_ROWS = 100_000;
    private const int BATCH = 500;

    private const array COLUMNS = ['date', 'action', 'label', 'outcome', 'actor', 'subject', 'target_type', 'target_id', 'target', 'origin', 'ip', 'user_agent', 'context'];

    public function __construct(
        private AuditEventRepository $events,
        private EntityManagerInterface $em,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param resource $stream
     */
    public function write($stream, AuditFilter $filter): void
    {
        self::line($stream, self::COLUMNS);

        $before = null;
        for ($written = 0; $written < self::MAX_ROWS; $written += \count($rows)) {
            $rows = $this->events->findPage($filter, $before, min(self::BATCH, self::MAX_ROWS - $written));
            if ([] === $rows) {
                return;
            }

            foreach ($rows as $event) {
                self::line($stream, $this->row($event));
                $before = $event->getId();
                // a long export must not keep every line in memory
                $this->em->detach($event);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function row(AuditEvent $event): array
    {
        return [
            $event->getOccurredAt()->format(\DATE_ATOM),
            $event->getAction()->value,
            $this->translator->trans($event->getAction()->translationKey()),
            $event->getOutcome()->value,
            (string) $event->getActorLabel(),
            (string) $event->getSubject()?->getEmail(),
            (string) $event->getTargetType(),
            (string) $event->getTargetId(),
            (string) $event->getTargetLabel(),
            $event->getOrigin()->value,
            (string) $event->getIp(),
            (string) $event->getUserAgent(),
            [] === $event->getContext() ? '' : json_encode($event->getContext(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
        ];
    }

    /**
     * A spreadsheet runs a cell that starts like a formula, and anyone chooses their User-Agent.
     *
     * @param resource     $stream
     * @param list<string> $cells
     */
    private static function line($stream, array $cells): void
    {
        fputcsv($stream, array_map(static fn (string $cell): string => 1 === preg_match('/^[=+\-@\t\r]/', $cell) ? "'".$cell : $cell, $cells), ',', '"', '');
    }
}
