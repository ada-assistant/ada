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
final class Version20261220145559 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE scheduled_task ADD ends_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE scheduled_task_run ADD message_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE scheduled_task_run ADD CONSTRAINT FK_4E211E98537A1329 FOREIGN KEY (message_id) REFERENCES chat_message (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_4E211E98537A1329 ON scheduled_task_run (message_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE scheduled_task DROP ends_at');
        $this->addSql('ALTER TABLE scheduled_task_run DROP CONSTRAINT FK_4E211E98537A1329');
        $this->addSql('DROP INDEX IDX_4E211E98537A1329');
        $this->addSql('ALTER TABLE scheduled_task_run DROP message_id');
    }
}
