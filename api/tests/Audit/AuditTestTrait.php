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

namespace App\Tests\Audit;

use Doctrine\DBAL\Connection;

trait AuditTestTrait
{
    /**
     * The journal, oldest first.
     *
     * @return list<array{action: string, outcome: string, actor_id: int|null, actor_label: string|null, subject_id: int|null,
     *                    target_type: string|null, target_id: string|null, target_label: string|null, origin: string, context: array<string, mixed>}>
     */
    private function journal(?string $action = null): array
    {
        $rows = self::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT action, outcome, actor_id, actor_label, subject_id, target_type, target_id, target_label, origin, context FROM audit_event ORDER BY id',
        );
        $rows = array_map(static function (array $row): array {
            $row['context'] = null === $row['context'] ? [] : json_decode($row['context'], true, flags: \JSON_THROW_ON_ERROR);
            foreach (['actor_id', 'subject_id'] as $key) {
                $row[$key] = null === $row[$key] ? null : (int) $row[$key];
            }

            return $row;
        }, $rows);

        return null === $action ? $rows : array_values(array_filter($rows, static fn (array $row) => $action === $row['action']));
    }

    /**
     * @return list<string>
     */
    private function actions(): array
    {
        return array_column($this->journal(), 'action');
    }

    private function resetLimiters(): void
    {
        self::getContainer()->get('cache.rate_limiter')->clear();
    }
}
