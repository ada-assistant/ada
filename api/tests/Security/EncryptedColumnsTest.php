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

namespace App\Tests\Security;

use App\Security\EncryptedColumns;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EncryptedColumnsTest extends KernelTestCase
{
    // a column added to this list must be one the rotation is meant to cover: add it knowingly
    public function testEveryEncryptedColumnOfTheMappingIsSeenByTheRotation(): void
    {
        $found = array_map(static fn (array $c): string => $c['table'].'.'.$c['column'], self::getContainer()->get(EncryptedColumns::class)->all());
        sort($found);

        self::assertSame([
            'calendar.url',
            'conversation.agent_context',
            'device_authorization_request.issued_token',
            'device_rpc_call.request',
            'device_rpc_call.response',
            'feed.url',
            'instance_config.document',
            'mcp_connector.access_token',
            'mcp_connector.headers',
            'mcp_connector.oauth_client_id',
            'mcp_connector.oauth_client_secret',
            'mcp_connector.refresh_token',
            'mcp_connector.url',
            'scheduled_task.note',
            'scheduled_task_run.trigger_payload',
            'totp_credential.secret',
        ], $found);
    }
}
