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

namespace App\Tool\Skill;

use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Mcp\McpCatalog;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsTool('skill_read', description: 'Read a skill, by the id listed under # Available Skills.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.skill_read', 'lucide:book-open', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::EVERYWHERE)])]
final readonly class SkillReadTool
{
    /**
     * @param ?McpCatalog $mcp nullable so tests can build this without a container — see App\Tool\Support\ToolMetadataRegistry
     */
    public function __construct(
        #[Autowire('%ada.bundled_skills_path%')]
        private string $bundledSkillsPath,
        private ?McpCatalog $mcp = null,
    ) {
    }

    public function __invoke(string $skill_id): string
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $skill_id)) {
            throw new \InvalidArgumentException(\sprintf('Invalid skill_id "%s". Only lowercase alphanumeric characters and hyphens are allowed.', $skill_id));
        }

        $file = $this->resolveSkillFile($skill_id);
        $content = null !== $file ? file_get_contents($file) : $this->mcp?->skillBody($skill_id);

        if (null === $content || false === $content) {
            throw new \RuntimeException(\sprintf('Skill "%s" not found.', $skill_id));
        }

        return ToolOutput::encode([
            'skill_id' => $skill_id,
            'content' => $content,
        ]);
    }

    private function resolveSkillFile(string $skillId): ?string
    {
        $file = $this->bundledSkillsPath.'/'.$skillId.'/SKILL.md';

        return is_file($file) ? $file : null;
    }
}
