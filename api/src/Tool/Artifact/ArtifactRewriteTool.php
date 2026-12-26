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

use App\Artifact\ArtifactRefused;
use App\Artifact\ArtifactWriter;
use App\Artifact\TurnArtifacts;
use App\Enum\ArtifactAuthor;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Tool\Support\ToolArgumentGuards;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('artifact_rewrite', description: 'Replace the whole source of an artifact, for a change too wide for artifact_update.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.artifact_update', 'lucide:panel-right', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, subagent: false)])]
final readonly class ArtifactRewriteTool
{
    use ToolArgumentGuards;

    public function __construct(
        private TurnArtifacts $turn,
        private ArtifactWriter $writer,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param string $id      the artifact id
     * @param string $content the whole new source
     * @param string $title   a new title, when it changes too
     */
    public function __invoke(string $id, string $content, string $title = ''): string
    {
        $artifact = $this->turn->find($this->requireString(trim($id), 'id'));
        // checked before anything is written: a refused name must not leave a new version behind
        $title = '' === trim($title) ? '' : $this->turn->title($artifact->getType(), trim($title));

        try {
            $version = $this->writer->revise($artifact, $content, ArtifactAuthor::ASSISTANT);
        } catch (ArtifactRefused $e) {
            throw new \InvalidArgumentException($e->getMessage(), previous: $e);
        }
        if ('' !== $title) {
            $artifact->setTitle($title);
        }
        $this->turn->written($artifact);
        $this->entityManager->flush();

        return ToolOutput::encode(['status' => 'shown_to_user', 'id' => $artifact->getUuid()->toRfc4122(), 'version' => $version->getNumber()]);
    }
}
