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

final class Version20261216221500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Count the times in a row a push service refused a subscription.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user_push_subscription ADD rejection_count INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user_push_subscription DROP rejection_count');
    }
}
