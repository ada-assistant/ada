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
final class Version20261212192737 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Facts inferred by the dream pass, and when it last read each person.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE memory_fact ADD derived BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE "user" ADD last_dream_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE memory_fact DROP derived');
        $this->addSql('ALTER TABLE "user" DROP last_dream_at');
    }
}
