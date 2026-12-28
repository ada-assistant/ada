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
use App\Enum\ArtifactType;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Tool\Support\ToolArgumentGuards;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('artifact_create', description: 'Create an artifact shown beside the conversation: a document, a slide deck, an interactive HTML page, an SVG, a diagram or a code file.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.artifact_create', 'lucide:panel-right', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, subagent: false)])]
final readonly class ArtifactCreateTool
{
    use ToolArgumentGuards;

    public function __construct(
        private TurnArtifacts $turn,
        private ArtifactWriter $writer,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param string $type    one of: document, slides, html, svg, diagram, code
     * @param string $title   a short title, shown above the artifact; for code, the file name, e.g. "backup.sh"
     * @param string $content the whole source: Markdown for a document or slides, a full HTML page, one <svg> element, Mermaid, or the code itself
     */
    public function __invoke(string $type, string $title, string $content): string
    {
        $kind = ArtifactType::tryFrom(strtolower(trim($type)));
        // an upload is what the user imports, never something written here
        if (null === $kind || $kind->isReadOnly()) {
            throw new \InvalidArgumentException('Parameter "type" must be one of: document, slides, html, svg, diagram, code.');
        }
        $title = $this->turn->title($kind, $this->requireString(trim($title), 'title'));

        try {
            $artifact = $this->writer->create($this->turn->owner(), $kind, $title, $content, ArtifactAuthor::ASSISTANT, $this->turn->level(), $this->turn->conversation());
        } catch (ArtifactRefused $e) {
            throw new \InvalidArgumentException($e->getMessage(), previous: $e);
        }
        $this->turn->written($artifact);
        $this->entityManager->flush();

        return ToolOutput::encode([
            'status' => 'shown_to_user',
            'id' => $artifact->getUuid()->toRfc4122(),
            'version' => $artifact->getCurrentVersion(),
            'note' => 'The artifact is open beside the conversation: do not paste its content in the answer. Say in a sentence what it is. Change it later with artifact_update.',
        ]);
    }
}
