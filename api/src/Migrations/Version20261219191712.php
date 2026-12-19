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
final class Version20261219191712 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Generated files belong to their owner\'s library: they outlive the conversation that made them.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE generated_media DROP CONSTRAINT fk_c17659139ac0396');
        $this->addSql('ALTER TABLE generated_media ADD temporary BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE generated_media ALTER conversation_id DROP NOT NULL');
        $this->addSql('ALTER TABLE generated_media ADD CONSTRAINT FK_C17659139AC0396 FOREIGN KEY (conversation_id) REFERENCES conversation (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('UPDATE generated_media SET temporary = true WHERE conversation_id IN (SELECT id FROM conversation WHERE temporary = true)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE generated_media DROP CONSTRAINT FK_C17659139AC0396');
        $this->addSql('ALTER TABLE generated_media DROP temporary');
        // a file whose conversation is gone has nowhere to go back to
        $this->addSql('DELETE FROM generated_media WHERE conversation_id IS NULL');
        $this->addSql('ALTER TABLE generated_media ALTER conversation_id SET NOT NULL');
        $this->addSql('ALTER TABLE generated_media ADD CONSTRAINT fk_c17659139ac0396 FOREIGN KEY (conversation_id) REFERENCES conversation (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
    }
}
