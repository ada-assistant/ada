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

namespace App\Security;

use App\Doctrine\Type\EncryptedStringType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Every column mapped as encrypted_string, read from the Doctrine metadata so that a column added later is
 * covered without a list to maintain. Rows are read in raw DBAL: the ORM would decrypt and rewrite whole entities.
 */
final readonly class EncryptedColumns
{
    public function __construct(
        private EntityManagerInterface $em,
        private Connection $connection,
    ) {
    }

    /**
     * @return list<array{table: string, id: string, column: string}>
     */
    public function all(): array
    {
        $columns = [];

        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass) {
                continue;
            }

            foreach ($metadata->fieldMappings as $mapping) {
                if (EncryptedStringType::NAME === $mapping->type) {
                    $columns[] = ['table' => $metadata->getTableName(), 'id' => $metadata->getSingleIdentifierColumnName(), 'column' => $mapping->columnName];
                }
            }
        }

        return $columns;
    }

    /**
     * The stored ciphertexts of a column by primary key, in batches; null and '' are not secrets.
     *
     * @param array{table: string, id: string, column: string} $column
     *
     * @return \Generator<int, string>
     */
    public function values(array $column, int $batch = 500): \Generator
    {
        $table = $this->connection->quoteSingleIdentifier($column['table']);
        $id = $this->connection->quoteSingleIdentifier($column['id']);
        $col = $this->connection->quoteSingleIdentifier($column['column']);
        $sql = \sprintf("SELECT %s, %s FROM %s WHERE %s > ? AND %s IS NOT NULL AND %s <> '' ORDER BY %s LIMIT %d", $id, $col, $table, $id, $col, $col, $id, max(1, $batch));

        $last = 0;
        do {
            $rows = $this->connection->executeQuery($sql, [$last], [ParameterType::INTEGER])->fetchAllNumeric();

            foreach ($rows as [$rowId, $value]) {
                yield (int) $rowId => (string) $value;
                $last = (int) $rowId;
            }
        } while ([] !== $rows);
    }

    /**
     * Writes only while the stored value is still the one that was read: a concurrent write with the current key wins.
     *
     * @param array{table: string, id: string, column: string} $column
     */
    public function replace(array $column, int $id, string $old, string $new): bool
    {
        $sql = \sprintf(
            'UPDATE %s SET %s = ? WHERE %s = ? AND %s = ?',
            $this->connection->quoteSingleIdentifier($column['table']),
            $this->connection->quoteSingleIdentifier($column['column']),
            $this->connection->quoteSingleIdentifier($column['id']),
            $this->connection->quoteSingleIdentifier($column['column']),
        );

        return 1 === $this->connection->executeStatement($sql, [$new, $id, $old]);
    }
}
