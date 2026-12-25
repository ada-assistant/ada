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

use App\Config\AdaConfig;
use App\Mcp\McpCatalog;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * @phpstan-type Skill array{skill_id: string, name: string, description: string,
 *   requires_setup: bool, runtime: bool, tools: list<string>}
 */
final readonly class SkillCatalog
{
    /**
     * @param ?McpCatalog $mcp nullable so tests can build this without a container — see App\Tool\Support\ToolMetadataRegistry
     */
    public function __construct(
        #[Autowire('%ada.bundled_skills_path%')]
        private string $bundledSkillsPath,
        private ?LoggerInterface $logger = null,
        private ?McpCatalog $mcp = null,
    ) {
    }

    /**
     * @return list<Skill>
     */
    public function all(): array
    {
        $skills = $this->loadSkillsFromDir($this->bundledSkillsPath);

        // merged last: a device's slug cannot collide with a bundled skill_id
        // in practice (App\Mcp\McpToolNaming prefixes it "device-"), and appending here — rather than
        // interleaving — keeps App\Ai\InputProcessor\SkillCatalogInputProcessor's own ordering
        // untouched
        foreach ($this->mcp?->skills() ?? [] as $skillId => $skill) {
            $skills[$skillId] ??= $skill;
        }

        return array_values($skills);
    }

    /**
     * The order a prompt lists skills and their tools in: never-gated first, setup-gated after,
     * runtime-discovered last, each group in catalog order. A user's setup or a connector then only
     * ever appends, and two users share everything up to the first thing only one of them has.
     *
     * @return list<Skill>
     */
    public function ordered(): array
    {
        $skills = $this->all();
        // usort is not stable on equal keys: the original index breaks the tie
        $index = array_flip(array_column($skills, 'skill_id'));
        usort($skills, static fn (array $a, array $b): int => [$a['runtime'], $a['requires_setup'], $index[$a['skill_id']]]
            <=> [$b['runtime'], $b['requires_setup'], $index[$b['skill_id']]]);

        return $skills;
    }

    /**
     * @return array<string, Skill>
     */
    private function loadSkillsFromDir(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $skills = [];
        foreach (glob($dir.'/*/SKILL.md') ?: [] as $file) {
            $skillId = basename(\dirname($file));

            // an id outside the pattern would be unreadable through skill_read
            if (!preg_match(AdaConfig::NAME_PATTERN, $skillId)) {
                continue;
            }

            $content = file_get_contents($file);
            if (false === $content) {
                continue;
            }

            $meta = $this->parseFrontMatter($content, $file);

            $skills[$skillId] = [
                'skill_id' => $skillId,
                'name' => \is_string($meta['name'] ?? null) ? $meta['name'] : $skillId,
                'description' => \is_string($meta['description'] ?? null) ? $meta['description'] : '',
                'requires_setup' => (bool) ($meta['requires-setup'] ?? false),
                // shipped on disk, known at deploy time — unlike a runtime source (see McpCatalog::skills())
                'runtime' => false,
                'tools' => $this->toolNames($meta['tools'] ?? null),
            ];
        }

        return $skills;
    }

    /**
     * Tools this skill unlocks once read (see SkillScopedToolRoundProcessor). Names are not
     * validated here (PromptBudgetTest does it): an unknown name simply unlocks nothing.
     *
     * @return list<string>
     */
    private function toolNames(mixed $raw): array
    {
        if (!\is_array($raw)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $name): string => \is_string($name) ? trim($name) : '', $raw),
            static fn (string $name): bool => '' !== $name,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function parseFrontMatter(string $content, string $file): array
    {
        if (!str_starts_with($content, '---')) {
            return [];
        }

        $end = strpos($content, '---', 3);
        if (false === $end) {
            return [];
        }

        $yaml = substr($content, 3, $end - 3);

        try {
            $parsed = Yaml::parse($yaml);
        } catch (ParseException $e) {
            // silence here degrades quietly and in two ways: an empty catalog line the model
            // cannot route on, and a lost requires-setup that ungates a skill whose tool is gone.
            // The usual cause is an unquoted description containing ": ".
            $this->logger?->warning('Skill "{file}" has invalid YAML front matter and is listed without metadata: {error}', [
                'file' => $file,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        return \is_array($parsed) ? $parsed : [];
    }
}
