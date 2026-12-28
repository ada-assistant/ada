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

final class Version20261228202451 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember which folder of the device a terminal conversation works in';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation ADD workspace_key VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation DROP workspace_key');
    }
}
