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

namespace App\Tests\Backup;

use App\Backup\TableClassification;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TableClassificationTest extends KernelTestCase
{
    // a table that is data is kept by a backup: it is data unless it says otherwise here, and a new table is read here
    private const array DATA = [
        'artifact', 'artifact_passage', 'artifact_version', 'audit_event', 'calendar', 'channel_account', 'channel_message_ref', 'channel_thread', 'chat_message',
        'conversation', 'device_session', 'doctrine_migration_versions', 'feed', 'generated_media', 'instance_config', 'known_browser', 'mcp_connector', 'memory',
        'memory_fact', 'memory_fact_archive', 'memory_theme', 'message_attachment', 'notification', 'passkey', 'project',
        'scheduled_task', 'scheduled_task_run', 'tool_approval_request', 'totp_credential', 'usage_record', 'user', 'user_device',
        'user_identity', 'user_push_subscription', 'user_token_usage',
    ];

    public function testEveryTableOfTheMappingIsClassified(): void
    {
        self::bootKernel();
        $tables = self::getContainer()->get(Connection::class)->createSchemaManager()->listTableNames();

        $unclassified = array_filter($tables, static fn (string $t): bool => !TableClassification::isInFlight($t) && !\in_array($t, self::DATA, true));

        self::assertSame([], array_values($unclassified), 'A new table is either data a backup keeps, or state in flight it empties: say which in TableClassification and in this test.');
    }

    public function testNoTableIsBothDataAndInFlight(): void
    {
        self::assertSame([], array_intersect(self::DATA, TableClassification::IN_FLIGHT));
    }
}
