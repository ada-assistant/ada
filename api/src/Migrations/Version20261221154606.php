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

namespace App\Migrations;

use App\Doctrine\Type\EncryptedStringType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Type;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261221154606 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Encrypt the feed URLs at rest';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE feed ALTER url TYPE TEXT');
    }

    public function postUp(Schema $schema): void
    {
        $type = Type::getType(EncryptedStringType::NAME);
        $platform = $this->connection->getDatabasePlatform();

        foreach ($this->connection->fetchAllKeyValue('SELECT id, url FROM feed') as $id => $url) {
            // an http(s) URL never starts with "v1:": a rerun does not encrypt twice
            if (str_starts_with($url, 'v1:')) {
                continue;
            }

            $this->connection->executeStatement('UPDATE feed SET url = ? WHERE id = ?', [$type->convertToDatabaseValue($url, $platform), $id]);
        }
    }

    public function preDown(Schema $schema): void
    {
        $type = Type::getType(EncryptedStringType::NAME);
        $platform = $this->connection->getDatabasePlatform();

        foreach ($this->connection->fetchAllKeyValue('SELECT id, url FROM feed') as $id => $url) {
            $this->connection->executeStatement('UPDATE feed SET url = ? WHERE id = ?', [$type->convertToPHPValue($url, $platform), $id]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE feed ALTER url TYPE VARCHAR(2048)');
    }
}
