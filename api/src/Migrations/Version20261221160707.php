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
final class Version20261221160707 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Heartbeats of the workers, gateways and recurring jobs';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE heartbeat (name VARCHAR(190) NOT NULL, beat_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, busy_since TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, failed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (name))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE heartbeat');
    }
}
