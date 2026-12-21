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

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261221201314 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The configuration of the instance, one encrypted document';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE instance_config (document TEXT NOT NULL, revision INT NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, id INT NOT NULL, updated_by_id INT DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_97EF5807896DBBDE ON instance_config (updated_by_id)');
        $this->addSql('ALTER TABLE instance_config ADD CONSTRAINT FK_97EF5807896DBBDE FOREIGN KEY (updated_by_id) REFERENCES "user" (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE instance_config DROP CONSTRAINT FK_97EF5807896DBBDE');
        $this->addSql('DROP TABLE instance_config');
    }
}
