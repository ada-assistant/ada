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

use App\Ai\Toolbox\ExplainingToolbox;
use App\Artifact\TurnArtifacts;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Repository\ArtifactVersionRepository;
use App\Tool\Support\ToolArgumentGuards;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('artifact_read', description: 'Read the current source of an artifact, or an earlier version of it.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.artifact_read', 'lucide:panel-right', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, subagent: false)])]
final readonly class ArtifactReadTool
{
    use ToolArgumentGuards;

    // a long source is paged rather than cut blindly by ExplainingToolbox's own cap
    private const int PAGE_CHARS = 16_000;

    public function __construct(
        private TurnArtifacts $turn,
        private ArtifactVersionRepository $versions,
    ) {
    }

    /**
     * @param string $id      the artifact id
     * @param int    $version a version number; 0 reads the current one
     * @param int    $offset  the character to start from, to continue a long source
     */
    public function __invoke(string $id, int $version = 0, int $offset = 0): string
    {
        $artifact = $this->turn->find($this->requireString(trim($id), 'id'));
        $found = $this->versions->findVersion($artifact, $version > 0 ? $version : null)
            ?? throw new \InvalidArgumentException(\sprintf('Version %d is not kept. The current one is %d.', $version, $artifact->getCurrentVersion()));

        $content = $found->getContent();
        $length = mb_strlen($content);
        $offset = max(0, min($offset, $length));
        $head = [
            'id' => $artifact->getUuid()->toRfc4122(),
            'type' => $artifact->getType()->value,
            'title' => $artifact->getTitle(),
            'version' => $found->getNumber(),
            'current_version' => $artifact->getCurrentVersion(),
            'last_edited_by' => $found->getAuthor()->value,
        ];
        if ($artifact->isFileTruncated()) {
            $head['import_note'] = 'The file was longer than what an import keeps: this source is its beginning only.';
        }

        // the cap counts the encoded result, where a quote or a line break is two characters: a page of
        // dense markup is shortened until it fits, and where to go on is said before the content, never after
        for ($size = self::PAGE_CHARS;; $size = intdiv($size * 3, 4)) {
            $output = $head;
            if ($offset + $size < $length) {
                $output['next_offset'] = $offset + $size;
                $output['note'] = 'The source continues: call again with offset = next_offset.';
            }
            $output['content'] = mb_substr($content, $offset, $size);
            $encoded = ToolOutput::encode($output);

            if (mb_strlen($encoded) <= ExplainingToolbox::MAX_RESULT_LENGTH || $size <= 1) {
                return $encoded;
            }
        }
    }
}
