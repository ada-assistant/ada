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
final class Version20261212163234 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Where a souvenir came from: how it reached the inbox, and the conversation it belongs to.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE memory ADD source VARCHAR(10) DEFAULT \'extracted\' NOT NULL');
        $this->addSql('ALTER TABLE memory ADD conversation_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE memory ADD CONSTRAINT FK_EA6D34359AC0396 FOREIGN KEY (conversation_id) REFERENCES conversation (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_EA6D34359AC0396 ON memory (conversation_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE memory DROP CONSTRAINT FK_EA6D34359AC0396');
        $this->addSql('DROP INDEX IDX_EA6D34359AC0396');
        $this->addSql('ALTER TABLE memory DROP source');
        $this->addSql('ALTER TABLE memory DROP conversation_id');
    }
}
