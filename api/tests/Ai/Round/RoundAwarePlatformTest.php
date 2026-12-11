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
use App\Ai\Round\RoundAwarePlatform;
use App\Ai\Round\RoundProcessorInterface;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class RoundAwarePlatformTest extends TestCase
{
    private function deferredResult(): DeferredResult
    {
        return new DeferredResult(
            $this->createStub(ResultConverterInterface::class),
            $this->createStub(RawResultInterface::class),
        );
    }

    /**
     * The only other direct PlatformInterface::invoke() caller (App\Ai\Tier\UtilityLlm) never
     * passes a MessageBag with a resolved toolset — this is its escape hatch.
     */
    public function testANonMessageBagInputBypassesTheChain(): void
    {
        $spy = new SpyRoundProcessor();
        $inner = $this->createMock(PlatformInterface::class);
        $inner->expects(self::once())->method('invoke')->with('model', 'plain string', ['tools' => 'ignored'])
            ->willReturn($this->deferredResult());

        $platform = new RoundAwarePlatform($inner, [$spy]);
        $platform->invoke('model', 'plain string', ['tools' => 'ignored']);

        self::assertSame(0, $spy->calls);
    }

    public function testAMessageBagWithNoToolsOptionBypassesTheChain(): void
    {
        $spy = new SpyRoundProcessor();
        $bag = new MessageBag(Message::ofUser('hi'));
        $inner = $this->createMock(PlatformInterface::class);
        $inner->expects(self::once())->method('invoke')->with('model', $bag, [])
            ->willReturn($this->deferredResult());

        $platform = new RoundAwarePlatform($inner, [$spy]);
        $platform->invoke('model', $bag, []);

        self::assertSame(0, $spy->calls);
    }

    /**
     * Runner::exposeTools() only ever leaves a flat name list or a resolved Tool[] in
     * $options['tools'] — a name list means the round hasn't reached PlatformInterface::invoke()
     * with resolved tools yet (or never will, e.g. UtilityLlm), so it must not trigger the chain.
     */
    public function testAFlatToolNameListBypassesTheChain(): void
    {
        $spy = new SpyRoundProcessor();
        $bag = new MessageBag(Message::ofUser('hi'));
        $options = ['tools' => ['web_fetch']];
        $inner = $this->createMock(PlatformInterface::class);
        $inner->expects(self::once())->method('invoke')->with('model', $bag, $options)
            ->willReturn($this->deferredResult());

        $platform = new RoundAwarePlatform($inner, [$spy]);
        $platform->invoke('model', $bag, $options);

        self::assertSame(0, $spy->calls);
    }

    public function testResolvedToolsRunTheChainInOrderAndForwardTheRewrittenOptions(): void
    {
        $bag = new MessageBag(Message::ofUser('hi'));
        $tool = new Tool(new ExecutionReference(\stdClass::class), 'web_fetch', 'description');

        $order = [];
        $first = new SpyRoundProcessor(static function (array $options) use (&$order): array {
            $order[] = 'first';
            $options['marker'] = 'first';

            return $options;
        });
        $second = new SpyRoundProcessor(static function (array $options) use (&$order): array {
            $order[] = 'second';
            $options['marker'] .= '-second';

            return $options;
        });

        $inner = $this->createMock(PlatformInterface::class);
        $inner->expects(self::once())->method('invoke')->with(
            'model',
            $bag,
            self::callback(static fn (array $options): bool => 'first-second' === ($options['marker'] ?? null)),
        )->willReturn($this->deferredResult());

        // registered in iteration order — RoundAwarePlatform runs them as handed over;
        // #[AutowireIterator] is what sorts by priority before they ever reach here
        $platform = new RoundAwarePlatform($inner, [$first, $second]);
        $platform->invoke('model', $bag, ['tools' => [$tool]]);

        self::assertSame(['first', 'second'], $order);
        self::assertSame(1, $first->calls);
        self::assertSame(1, $second->calls);
    }
}

final class SpyRoundProcessor implements RoundProcessorInterface
{
    public int $calls = 0;

    public function __construct(
        private readonly ?\Closure $mutate = null,
    ) {
    }

    public function process(Round $round): void
    {
        ++$this->calls;

        if (null !== $this->mutate) {
            $round->setOptions(($this->mutate)($round->getOptions()));
        }
    }
}
