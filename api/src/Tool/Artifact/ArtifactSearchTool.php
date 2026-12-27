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

use App\Ai\Citation\CitationRegistry;
use App\Artifact\TurnArtifacts;
use App\Entity\ArtifactPassage;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Http\AppUrl;
use App\Tool\Support\ToolArgumentGuards;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesInterface;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesTrait;
use Symfony\AI\Agent\Toolbox\Source\Source;

#[AsTool('artifact_search', description: 'Search the text of the user\'s library, the documents they imported and the artifacts made for them, by words; returns the passages that match.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.artifact_search', 'lucide:file-search', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, subagent: false, temporary: false)])]
final class ArtifactSearchTool implements HasSourcesInterface
{
    use HasSourcesTrait;
    use ToolArgumentGuards;

    private const int MAX_RESULTS = 10;

    public function __construct(
        private readonly TurnArtifacts $turn,
        private readonly CitationRegistry $citations,
        private readonly AppUrl $appUrl,
    ) {
    }

    /**
     * @param string $query a few distinctive words to look for, in the language of the documents
     * @param int    $limit how many passages to return, 10 at most
     */
    public function __invoke(string $query, int $limit = 6): string
    {
        $passages = $this->turn->passages($this->requireString(trim($query), 'query'), max(1, min($limit, self::MAX_RESULTS)));

        $output = ['results' => array_map($this->result(...), $passages)];
        $notes = [] === $passages
            ? ['Nothing matches these words. Try others (a synonym, the words the document itself would use) before saying it is not there.']
            : ['A result is an excerpt: artifact_read with its id and offset gives what comes around it.'];
        if (!$this->turn->level()->isPrivate()) {
            $notes[] = 'What the user keeps private is not searched by this model.';
        }
        $output['note'] = implode(' ', $notes);

        return ToolOutput::encode($output);
    }

    /**
     * @return array<string, int|string>
     */
    private function result(ArtifactPassage $passage): array
    {
        $artifact = $passage->getArtifact();
        $uuid = $artifact->getUuid()->toRfc4122();
        $url = $this->appUrl->absolute('/library/'.$uuid);
        // several passages of one document are one source
        if (!\in_array($url, array_map(static fn (Source $source): string => $source->getReference(), $this->getSourceCollection()->all()), true)) {
            $this->addSource(new Source($artifact->getTitle(), $url, ''));
        }

        return [
            'id' => $uuid,
            'title' => $artifact->getTitle(),
            'type' => $artifact->getType()->value,
            'ref' => $this->citations->ref($url),
            'offset' => $passage->getStartOffset(),
            'text' => $passage->getContent(),
        ];
    }
}
