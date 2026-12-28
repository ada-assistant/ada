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

final class Version20261228163029 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the Relying Party a passkey was registered on and widen its signature counter';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE passkey ADD rp_id VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE passkey ALTER counter TYPE BIGINT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE passkey DROP rp_id');
        $this->addSql('ALTER TABLE passkey ALTER counter TYPE INT');
    }
}
