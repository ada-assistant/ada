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
final class Version20261220151451 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE scheduled_task ADD notify_mode VARCHAR(255) DEFAULT \'always\' NOT NULL');
        $this->addSql('ALTER TABLE scheduled_task ADD remember BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE scheduled_task ADD note TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE scheduled_task ADD note_updated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE scheduled_task ADD note_privacy VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE scheduled_task_run ADD privacy VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE scheduled_task_run ADD steps JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE scheduled_task DROP notify_mode');
        $this->addSql('ALTER TABLE scheduled_task DROP remember');
        $this->addSql('ALTER TABLE scheduled_task DROP note');
        $this->addSql('ALTER TABLE scheduled_task DROP note_updated_at');
        $this->addSql('ALTER TABLE scheduled_task DROP note_privacy');
        $this->addSql('ALTER TABLE scheduled_task_run DROP privacy');
        $this->addSql('ALTER TABLE scheduled_task_run DROP steps');
    }
}
