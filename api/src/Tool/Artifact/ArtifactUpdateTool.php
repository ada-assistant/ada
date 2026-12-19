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
use App\Repository\ArtifactVersionRepository;
use App\Tool\Support\ToolArgumentGuards;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('artifact_update', description: 'Change part of an artifact by replacing one exact passage of its source with another.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.artifact_update', 'lucide:panel-right', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, subagent: false)])]
final readonly class ArtifactUpdateTool
{
    use ToolArgumentGuards;

    public function __construct(
        private TurnArtifacts $turn,
        private ArtifactWriter $writer,
        private ArtifactVersionRepository $versions,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param string $id       the artifact id
     * @param string $old_text the passage to replace, copied exactly from the current source; it must occur once
     * @param string $new_text what replaces it; empty removes the passage
     */
    public function __invoke(string $id, string $old_text, string $new_text = ''): string
    {
        $artifact = $this->turn->find($this->requireString(trim($id), 'id'));
        $this->requireString($old_text, 'old_text');

        $source = $this->versions->findVersion($artifact)?->getContent() ?? '';
        $old = str_replace(["\r\n", "\r"], "\n", $old_text);
        $count = substr_count($source, $old);
        if (0 === $count) {
            throw new \InvalidArgumentException('"old_text" is not in the artifact. It must match the current source exactly, spaces and line breaks included: read it with artifact_read first.');
        }
        if ($count > 1) {
            throw new \InvalidArgumentException(\sprintf('"old_text" occurs %d times in the artifact. Include more of the surrounding text so it occurs once.', $count));
        }

        try {
            $version = $this->writer->revise($artifact, str_replace($old, $new_text, $source), ArtifactAuthor::ASSISTANT);
        } catch (ArtifactRefused $e) {
            throw new \InvalidArgumentException($e->getMessage(), previous: $e);
        }
        $this->turn->written($artifact);
        $this->entityManager->flush();

        return ToolOutput::encode(['status' => 'shown_to_user', 'id' => $artifact->getUuid()->toRfc4122(), 'version' => $version->getNumber()]);
    }
}
