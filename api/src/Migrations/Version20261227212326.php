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

final class Version20261227212326 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tie the written memory notes to the facts they were written from';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE memory_theme ADD facts_token VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE memory_theme ADD written_token VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE memory_theme DROP facts_token');
        $this->addSql('ALTER TABLE memory_theme DROP written_token');
    }
}
