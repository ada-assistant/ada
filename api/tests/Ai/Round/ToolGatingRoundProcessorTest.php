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

namespace App\Tests\Ai\Round;

use App\Ai\Round\Round;
use App\Ai\Round\ToolGatingRoundProcessor;
use App\Tool\Support\SetupAwareToolInterface;
use App\Tool\Support\SetupAwareToolRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class ToolGatingRoundProcessorTest extends TestCase
{
    public function testCoreToolClassIsAlwaysKept(): void
    {
        $processor = $this->makeProcessor([]);

        $tool = new Tool(new ExecutionReference(\stdClass::class), 'memory_save', 'description');
        $round = new Round('gpt', new MessageBag(), ['tools' => [$tool]]);

        $processor->process($round);

        self::assertSame([$tool], $round->getOptions()['tools']);
    }

    public function testManagedToolNotSetUpIsRemoved(): void
    {
        $processor = $this->makeProcessor([new FakeGatedTool('news', isSetUp: false)]);

        $tool = new Tool(new ExecutionReference(FakeGatedTool::class), 'news_search', 'description');
        $round = new Round('gpt', new MessageBag(), ['tools' => [$tool]]);

        $processor->process($round);

        // gone with its key: an empty "tools" would reach the provider, and a strict one answers 400
        self::assertArrayNotHasKey('tools', $round->getOptions());
    }

    public function testManagedToolSetUpIsKept(): void
    {
        $processor = $this->makeProcessor([new FakeGatedTool('news', isSetUp: true)]);

        $tool = new Tool(new ExecutionReference(FakeGatedTool::class), 'news_search', 'description');
        $round = new Round('gpt', new MessageBag(), ['tools' => [$tool]]);

        $processor->process($round);

        self::assertSame([$tool], $round->getOptions()['tools']);
    }

    public function testMixOfCoreAndGatedToolsFiltersOnlyTheGatedOne(): void
    {
        $processor = $this->makeProcessor([new FakeGatedTool('github', isSetUp: false)]);

        $core = new Tool(new ExecutionReference(\stdClass::class), 'memory_save', 'description');
        $gated = new Tool(new ExecutionReference(FakeGatedTool::class), 'github_list_repositories', 'description');
        $round = new Round('gpt', new MessageBag(), ['tools' => [$core, $gated]]);

        $processor->process($round);

        self::assertSame([$core], $round->getOptions()['tools']);
    }

    public function testEmptyToolsOptionIsLeftUntouched(): void
    {
        $processor = $this->makeProcessor([]);
        $round = new Round('gpt', new MessageBag(), ['tools' => []]);

        $processor->process($round);

        self::assertSame(['tools' => []], $round->getOptions());
    }

    public function testMissingToolsOptionIsANoop(): void
    {
        $processor = $this->makeProcessor([]);
        $round = new Round('gpt', new MessageBag(), []);

        $processor->process($round);

        self::assertSame([], $round->getOptions());
    }

    /**
     * @param list<SetupAwareToolInterface> $tools
     */
    private function makeProcessor(array $tools): ToolGatingRoundProcessor
    {
        return new ToolGatingRoundProcessor(new SetupAwareToolRegistry($tools));
    }
}

final class FakeGatedTool implements SetupAwareToolInterface
{
    public function __construct(
        private readonly string $key,
        private readonly bool $isSetUp,
    ) {
    }

    public function setupKey(): string
    {
        return $this->key;
    }

    public function isSetUp(): bool
    {
        return $this->isSetUp;
    }
}
