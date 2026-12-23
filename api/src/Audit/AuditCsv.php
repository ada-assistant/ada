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
use App\Http\CsvLine;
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
        CsvLine::write($stream, self::COLUMNS);

        $before = null;
        for ($written = 0; $written < self::MAX_ROWS; $written += \count($rows)) {
            $rows = $this->events->findPage($filter, $before, min(self::BATCH, self::MAX_ROWS - $written));
            if ([] === $rows) {
                return;
            }

            foreach ($rows as $event) {
                CsvLine::write($stream, $this->row($event));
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
            (string) AdminAuditView::targetLabel($event),
            $event->getOrigin()->value,
            (string) $event->getIp(),
            (string) $event->getUserAgent(),
            [] === ($context = AdminAuditView::context($event)) ? '' : json_encode($context, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
        ];
    }
}
