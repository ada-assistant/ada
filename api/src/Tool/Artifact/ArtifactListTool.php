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

namespace App\Tool\Artifact;

use App\Artifact\TurnArtifacts;
use App\Entity\Artifact;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('artifact_list', description: 'List the artifacts of the user, most recent first, to find one made in another conversation.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.artifact_read', 'lucide:panel-right', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, subagent: false)])]
final readonly class ArtifactListTool
{
    private const int LIMIT = 20;

    public function __construct(private TurnArtifacts $turn)
    {
    }

    /**
     * @param string $query words of the title to look for; empty lists the most recent ones
     */
    public function __invoke(string $query = ''): string
    {
        return ToolOutput::encode(['artifacts' => array_map(static fn (Artifact $artifact): array => [
            'id' => $artifact->getUuid()->toRfc4122(),
            'type' => $artifact->getType()->value,
            'title' => $artifact->getTitle(),
            'version' => $artifact->getCurrentVersion(),
            'updated_at' => $artifact->getUpdatedAt()->format('Y-m-d'),
        ], $this->turn->search($query, self::LIMIT))]);
    }
}
