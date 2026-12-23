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

namespace App\Tests\Ai\Streaming;

use App\Ai\Platform\ConfiguredPlatforms;
use App\Ai\Round\FinalRoundRoundProcessor;
use App\Ai\Streaming\EmptyAnswerRescuer;
use App\Ai\Tier\Tier;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\ResultConverterInterface;

final class EmptyAnswerRescuerTest extends TestCase
{
    public function testAsksForTheAnswerWithoutToolsNorStreaming(): void
    {
        $seen = [];
        $rescuer = $this->rescuer(static function (string $model, MessageBag $bag, array $options) use (&$seen): string {
            $seen = ['model' => $model, 'bag' => $bag, 'options' => $options];

            return '<think>hmm</think>The synthesis.';
        });
        $bag = new MessageBag(Message::ofUser('Watch'));

        $answer = $rescuer->rescue($this->tier(), $bag, ['stream' => true, 'stream_options' => ['include_usage' => true], 'max_tokens' => 100, 'tools' => ['x'], 'temperature' => 1]);

        self::assertSame('The synthesis.', $answer);
        self::assertSame('m', $seen['model']);
        self::assertSame(['max_tokens' => 100, 'temperature' => 1], $seen['options']);
        $last = $seen['bag']->latestAs(Role::User);
        self::assertInstanceOf(UserMessage::class, $last);
        self::assertSame(FinalRoundRoundProcessor::FINAL_ANSWER_REQUEST, $last->asText());
    }

    public function testAFailedCallIsAnEmptyAnswer(): void
    {
        $rescuer = $this->rescuer(static function (): string {
            throw new \RuntimeException('boom');
        });

        self::assertSame('', $rescuer->rescue($this->tier(), new MessageBag(Message::ofUser('Watch')), []));
    }

    /**
     * @param \Closure(string, MessageBag, array<string, mixed>): string $respond
     */
    private function rescuer(\Closure $respond): EmptyAnswerRescuer
    {
        $platform = new class($respond, $this->createStub(RawResultInterface::class)) implements PlatformInterface {
            public function __construct(private readonly \Closure $respond, private readonly RawResultInterface $raw)
            {
            }

            public function invoke(Model|string $model, array|string|object $input, array $options = []): DeferredResult
            {
                $text = ($this->respond)((string) $model, $input, $options);
                $converter = new class($text) implements ResultConverterInterface {
                    public function __construct(private readonly string $text)
                    {
                    }

                    public function supports(Model $model): bool
                    {
                        return true;
                    }

                    public function convert(RawResultInterface $result, array $options = []): TextResult
                    {
                        return new TextResult($this->text);
                    }

                    public function getTokenUsageExtractor(): null
                    {
                        return null;
                    }
                };

                return new DeferredResult($converter, $this->raw);
            }

            public function getModelCatalog(): \Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface
            {
                throw new \LogicException('unused');
            }
        };

        $platforms = $this->createStub(ConfiguredPlatforms::class);
        $platforms->method('get')->willReturnCallback(static fn (string $name): PlatformInterface => 'p' === $name ? $platform : throw new \LogicException($name));

        return new EmptyAnswerRescuer($platforms, new NullLogger());
    }

    private function tier(): Tier
    {
        return new Tier('fast', 'Fast', '', 'p', 'm', [], 1.0, true);
    }
}
