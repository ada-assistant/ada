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

use App\Config\InstanceConfigStore;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ConfigImportCommandTest extends KernelTestCase
{
    // a config.json as 0.5 read it: a provider has no type yet
    private const array DOCUMENT = [
        'platforms' => ['mistral' => ['base_url' => 'https://api.mistral.ai', 'api_key' => 'sk-very-secret']],
        'models' => ['small' => ['platform' => 'mistral', 'model' => 'mistral-small-latest']],
        'agents' => ['fast' => ['model' => 'small', 'label' => 'Fast', 'description' => 'Quick everyday answers', 'default' => true]],
        'web_search' => ['api_key' => 'tvly-secret'],
        'advanced' => ['max_tool_calls' => 12, 'memory' => ['model' => 'small']],
    ];

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testTheFileBecomesTheFirstConfiguration(): void
    {
        [$code, $output] = $this->import(json_encode(self::DOCUMENT, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT));

        self::assertSame(Command::SUCCESS, $code, $output);
        self::assertStringContainsString('platforms, models, agents, web_search, advanced', $output);
        self::assertStringNotContainsString('sk-very-secret', $output);
        self::assertStringNotContainsString('tvly-secret', $output);

        $store = self::getContainer()->get(InstanceConfigStore::class);
        self::assertSame(1, $store->revision());
        self::assertSame(self::DOCUMENT, $store->current()->toArray());

        $row = $this->connection()->fetchAssociative('SELECT document, updated_by_id FROM instance_config');
        self::assertStringNotContainsString('sk-very-secret', $row['document']);
        self::assertNull($row['updated_by_id']);

        $event = $this->connection()->fetchAssociative('SELECT action, origin, actor_id, target_label, context FROM audit_event');
        self::assertSame(['admin.config_changed', 'console', null, 'import'], [$event['action'], $event['origin'], $event['actor_id'], $event['target_label']]);
        self::assertSame(['sections' => 'platforms, models, agents, web_search, advanced', 'revision' => 1], json_decode($event['context'], true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testAnInstanceAlreadyConfiguredIsLeftAsItIs(): void
    {
        $this->import(json_encode(self::DOCUMENT, \JSON_THROW_ON_ERROR));

        [$code, $output] = $this->import(json_encode(['platforms' => ['other' => ['base_url' => 'https://example.com']]], \JSON_THROW_ON_ERROR));

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('already configured', $output);
        $store = self::getContainer()->get(InstanceConfigStore::class);
        self::assertSame(1, $store->revision());
        self::assertSame(self::DOCUMENT, $store->current()->toArray());
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM audit_event'));
    }

    #[DataProvider('refusedFiles')]
    public function testAFileThatCannotBeImportedWritesNothing(string $content, string $expected): void
    {
        [$code, $output] = $this->import($content);

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString($expected, $output);
        self::assertStringNotContainsString('sk-very-secret', $output);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM instance_config'));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM audit_event'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedFiles(): iterable
    {
        yield 'nothing on the standard input' => ['', 'ada:config:import < config.json'];
        yield 'not JSON' => ['{"platforms": ', 'invalid JSON'];
        yield 'an empty document' => ['{}', 'holds no configuration'];
        yield 'a key 0.5 had already removed' => [json_encode(self::DOCUMENT + ['plugins' => []], \JSON_THROW_ON_ERROR), '"plugins"'];
        yield 'a key no version knows' => [json_encode(['plateforms' => []] + self::DOCUMENT, \JSON_THROW_ON_ERROR), 'unknown key "plateforms"'];
        yield 'a model on a provider that does not exist' => [
            json_encode(['models' => ['small' => ['platform' => 'nowhere', 'model' => 'x']]] + self::DOCUMENT, \JSON_THROW_ON_ERROR),
            'nowhere',
        ];
    }

    /**
     * @return array{int, string}
     */
    private function import(string $content): array
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('ada:config:import'));
        $tester->setInputs([$content]);
        $code = $tester->execute([]);

        // SymfonyStyle wraps a long message: compare on one line
        return [$code, (string) preg_replace('/\s+/', ' ', $tester->getDisplay())];
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
