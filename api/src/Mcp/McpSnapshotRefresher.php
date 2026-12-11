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

namespace App\Mcp;

use App\Entity\McpConnector;
use App\Integration\SourceSyncRecorder;
use App\Mcp\Exception\McpException;
use Mcp\Schema\Tool as SdkTool;

/**
 * Connects once, reads the instructions and the full tool list of a connector and writes them onto
 * the entity (the controller flushes). Its outcome is recorded on the connector either way; a
 * failure leaves the last good snapshot in place and is rethrown.
 */
class McpSnapshotRefresher
{
    public function __construct(
        private readonly McpConnectionFactory $connectionFactory,
        private readonly SourceSyncRecorder $sync,
    ) {
    }

    public function refresh(McpConnector $connector): int
    {
        try {
            $connection = $this->connectionFactory->create($connector);

            try {
                $instructions = $connection->instructions();
                $tools = $connection->tools();
            } finally {
                $connection->disconnect();
            }

            $snapshot = McpSnapshotBuilder::build($connector, array_map($this->toRawTool(...), $tools));
        } catch (McpException $e) {
            $this->sync->failed($connector, $e->reason());

            throw $e;
        }

        $connector->setToolsSnapshot($snapshot);
        $connector->setInstructions($instructions);
        $this->sync->succeeded($connector, \count($snapshot));

        return \count($snapshot);
    }

    /**
     * @return array{name: string, title: ?string, description: ?string, input_schema: array<string, mixed>, read_only: ?bool}
     */
    private function toRawTool(SdkTool $tool): array
    {
        return [
            'name' => $tool->name,
            'title' => $tool->title,
            'description' => $tool->description,
            'input_schema' => $tool->inputSchema,
            'read_only' => $tool->annotations?->readOnlyHint,
        ];
    }
}
