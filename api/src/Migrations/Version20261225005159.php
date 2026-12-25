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
final class Version20261225005159 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'What a conversation read of its owner\'s memory on its first turn';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation ADD memory_snapshot TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE conversation ADD memory_snapshot_level VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation DROP memory_snapshot');
        $this->addSql('ALTER TABLE conversation DROP memory_snapshot_level');
    }
}
