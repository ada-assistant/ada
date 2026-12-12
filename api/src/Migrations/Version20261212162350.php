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
final class Version20261212162350 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A written synthesis for each memory theme.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE memory_theme ADD synthesis TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE memory_theme ADD public_synthesis TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE memory_theme ADD synthesis_stale BOOLEAN DEFAULT true NOT NULL');
        $this->addSql('ALTER TABLE memory_theme ADD synthesis_updated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE memory_theme DROP synthesis');
        $this->addSql('ALTER TABLE memory_theme DROP public_synthesis');
        $this->addSql('ALTER TABLE memory_theme DROP synthesis_stale');
        $this->addSql('ALTER TABLE memory_theme DROP synthesis_updated_at');
    }
}
