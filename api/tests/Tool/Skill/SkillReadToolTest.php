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

use App\Tool\Skill\SkillReadTool;
use PHPUnit\Framework\TestCase;

final class SkillReadToolTest extends TestCase
{
    private string $tempDir;
    private SkillReadTool $tool;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().'/ada_skills_read_'.uniqid();
        mkdir($this->tempDir, 0755, true);
        $this->tool = new SkillReadTool($this->tempDir);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }
    }

    private function removeDirectory(string $dir): void
    {
        $items = glob($dir.'/*') ?: [];
        foreach ($items as $item) {
            is_dir($item) ? $this->removeDirectory($item) : unlink($item);
        }
        rmdir($dir);
    }

    private function createSkill(string $skillId, string $content): void
    {
        $dir = $this->tempDir.'/'.$skillId;
        mkdir($dir, 0755, true);
        file_put_contents($dir.'/SKILL.md', $content);
    }

    public function testInvokeReturnsValidJson(): void
    {
        $this->createSkill('git', '# Git Skill');

        $result = ($this->tool)('git');

        $this->assertJson($result);
    }

    public function testInvokeReturnsSkillContent(): void
    {
        $content = "---\nname: \"git\"\n---\n# Git Skill\nYou are a git expert.";
        $this->createSkill('git', $content);

        $result = ($this->tool)('git');

        /** @var array<string, string> $data */
        $data = json_decode($result, true);

        $this->assertSame('git', $data['skill_id']);
        $this->assertSame($content, $data['content']);
    }

    public function testInvokeThrowsForNonExistentSkill(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Skill "nonexistent" not found.');

        ($this->tool)('nonexistent');
    }

    public function testInvokeThrowsForPathTraversalAttempt(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ($this->tool)('../etc/passwd');
    }

    public function testInvokeThrowsForSlashInSkillId(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ($this->tool)('some/path');
    }

    public function testInvokeThrowsForDotDotSkillId(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ($this->tool)('..');
    }

    public function testInvokeAllowsHyphens(): void
    {
        $this->createSkill('my-skill', '# My Skill');

        $result = ($this->tool)('my-skill');

        /** @var array<string, string> $data */
        $data = json_decode($result, true);

        $this->assertSame('my-skill', $data['skill_id']);
    }

    public function testInvokeThrowsForUnderscoreInSkillId(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ($this->tool)('my_skill');
    }
}
