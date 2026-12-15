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

namespace App\Tests\Command;

use App\Command\ConfigValidateCommand;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

final class ConfigValidateCommandTest extends KernelTestCase
{
    /** @var list<string> */
    private array $tmpFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $file) {
            @unlink($file);
        }
        $this->tmpFiles = [];

        parent::tearDown();
    }

    public function testValidatesTheActiveConfigByDefault(): void
    {
        [$exitCode, $text] = $this->validate(null);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('fast', $text);
        self::assertStringContainsString('medium', $text);
        self::assertStringContainsString('private', $text);
        self::assertStringContainsString('The configuration is valid.', $text);
        self::assertStringContainsString('cache:clear', $text);
    }

    public function testAcceptsAValidCandidateFile(): void
    {
        [$exitCode, $text] = $this->validate($this->file('{
            "platforms": {"p": {"base_url": "https://example.test"}},
            "models": {"m": {"platform": "p", "model": "x"}},
            "agents": {"fast": {"model": "m"}}
        }'));

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('The configuration is valid.', $text);
    }

    public function testListsTheMessagingAppsAndWarnsAboutANameNoPlatformAnswersTo(): void
    {
        [$exitCode, $text] = $this->validate($this->file('{
            "platforms": {"p": {"base_url": "https://example.test"}},
            "models": {"m": {"platform": "p", "model": "x"}},
            "agents": {"fast": {"model": "m"}},
            "channels": {"mattermost": {"base_url": "https://chat.example.test", "bot_token": "t"}, "matermost": {}}
        }'));

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('mattermost, matermost', $text);
        self::assertStringContainsString('"channels.matermost" names no messaging app this version knows', $text);
        self::assertStringNotContainsString('"channels.mattermost" names', $text);
    }

    public function testWarnsWhenNoTierIsDeclared(): void
    {
        [$exitCode, $text] = $this->validate($this->file('{}'));

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('No agent tier is declared', $text);
    }

    public function testRejectsInvalidJson(): void
    {
        [$exitCode, $text] = $this->validate($this->file('{"platforms": '));

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Invalid JSON', $text);
    }

    public function testRejectsAnUnknownModelReference(): void
    {
        [$exitCode, $text] = $this->validate($this->file('{
            "platforms": {"p": {"base_url": "https://example.test"}},
            "models": {"m": {"platform": "p", "model": "x"}},
            "agents": {"fast": {"model": "ghost"}}
        }'));

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('unknown model "ghost"', $text);
    }

    public function testRejectsALeftoverPluginsSection(): void
    {
        [$exitCode, $text] = $this->validate($this->file('{"plugins": {"weather": {"enabled": true}}}'));

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('"plugins" section was removed', $text);
    }

    public function testRejectsAMalformedSsoProvider(): void
    {
        [$exitCode, $text] = $this->validate($this->file('{"sso": {"authelia": {"client_secret": 12}}}'));

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('sso.authelia.client_secret', $text);
    }

    public function testRejectsAMissingFile(): void
    {
        [$exitCode, $text] = $this->validate(sys_get_temp_dir().'/ada_cfg_does_not_exist.json');

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('does not exist', $text);
    }

    public function testNeverPrintsApiKeys(): void
    {
        [$exitCode, $text] = $this->validate($this->file('{
            "platforms": {"p": {"base_url": "https://example.test", "api_key": "sk-top-secret"}},
            "models": {"m": {"platform": "p", "model": "x"}},
            "agents": {"fast": {"model": "m"}}
        }'));

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringNotContainsString('sk-top-secret', $text);
    }

    /**
     * @return array{int, string}
     */
    private function validate(?string $path): array
    {
        $command = self::getContainer()->get(ConfigValidateCommand::class);

        $buffered = new BufferedOutput();
        $exitCode = $command(new SymfonyStyle(new ArrayInput([]), $buffered), $path);

        return [$exitCode, $buffered->fetch()];
    }

    private function file(string $json): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ada_cfg_').'.json';
        file_put_contents($path, $json);
        $this->tmpFiles[] = $path;

        return $path;
    }
}
