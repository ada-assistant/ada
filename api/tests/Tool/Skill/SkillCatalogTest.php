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

namespace App\Tests\Tool\Skill;

use App\Tool\Skill\SkillCatalog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SkillCatalogTest extends TestCase
{
    /** @var list<string> */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        $filesystem = new Filesystem();
        foreach ($this->tmpDirs as $dir) {
            $filesystem->remove($dir);
        }
        $this->tmpDirs = [];
    }

    /**
     * Creates a throwaway skills root containing one SKILL.md per given skill id.
     *
     * @param array<string, string> $skills skill id => front matter name
     */
    private function skillsDir(array $skills): string
    {
        $dir = sys_get_temp_dir().'/ada_skills_'.uniqid();
        $this->tmpDirs[] = $dir;

        foreach ($skills as $skillId => $name) {
            mkdir($dir.'/'.$skillId, 0o777, true);
            file_put_contents($dir.'/'.$skillId.'/SKILL.md', "---\nname: {$name}\ndescription: {$name} description\n---\n\n# {$name}\n");
        }

        return $dir;
    }

    /**
     * @param list<array{skill_id: string, name: string, description: string, requires_setup: bool}> $skills
     *
     * @return array<string, array{skill_id: string, name: string, description: string, requires_setup: bool}>
     */
    private function indexById(array $skills): array
    {
        $byId = [];
        foreach ($skills as $skill) {
            $byId[$skill['skill_id']] = $skill;
        }

        return $byId;
    }

    public function testBundledSkillsIncludeBriefing(): void
    {
        $catalog = new SkillCatalog(\dirname(__DIR__, 4).'/skills');

        $byId = $this->indexById($catalog->all());

        self::assertArrayHasKey('briefing', $byId, 'The daily briefing skill should be discoverable.');
        self::assertSame('briefing', $byId['briefing']['name']);
        self::assertNotSame('', $byId['briefing']['description']);
    }

    public function testInvalidSkillIdDirectoriesAreSkipped(): void
    {
        $catalog = new SkillCatalog($this->skillsDir(['valid-skill' => 'valid', 'Invalid_Skill' => 'invalid']));

        $byId = $this->indexById($catalog->all());
        self::assertArrayHasKey('valid-skill', $byId);
        self::assertArrayNotHasKey('Invalid_Skill', $byId);
    }
}
