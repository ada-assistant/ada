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
final class Version20261219194922 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'What the assistant is told, for itself only, when an artifact was edited by hand.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE artifact ADD user_edit_pending BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE chat_message ADD model_note TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE artifact DROP user_edit_pending');
        $this->addSql('ALTER TABLE chat_message DROP model_note');
    }
}
