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
final class Version20261223162524 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'When an account first signed in';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD first_signed_in_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        // an account somebody already gets into is not a new one: its next unknown browser is announced
        $this->addSql('UPDATE "user" SET first_signed_in_at = CURRENT_TIMESTAMP WHERE password IS NOT NULL OR id IN (SELECT user_id FROM user_identity) OR id IN (SELECT user_id FROM passkey)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" DROP first_signed_in_at');
    }
}
