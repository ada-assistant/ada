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

final class Version20261228220537 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record when a worker last waited for the answer of a device call';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE device_rpc_call ADD waited_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE device_rpc_call DROP waited_at');
    }
}
