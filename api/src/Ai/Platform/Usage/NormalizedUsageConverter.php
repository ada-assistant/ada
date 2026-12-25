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

namespace App\Ai\Platform\Usage;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
use Symfony\AI\Platform\Result\Stream\CompleteEvent;
use Symfony\AI\Platform\Result\Stream\DeltaEvent;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\TokenUsage\TokenUsageAggregation;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

/**
 * A bridge's converter whose usage goes through $normalize, for a plain answer and for a stream alike.
 * A stream reports one usage per request: Anthropic sends its input when it starts and its output when
 * it ends, and "the last usage" has to be the whole request for the context gauge.
 */
final readonly class NormalizedUsageConverter implements ResultConverterInterface
{
    /**
     * @param \Closure(TokenUsageInterface): TokenUsage $normalize
     */
    public function __construct(
        private ResultConverterInterface $converter,
        private \Closure $normalize,
    ) {
    }

    public function supports(Model $model): bool
    {
        return $this->converter->supports($model);
    }

    public function convert(RawResultInterface $result, array $options = []): ResultInterface
    {
        $converted = $this->converter->convert($result, $options);

        if ($converted instanceof StreamResult) {
            $normalize = $this->normalize;
            // first in line: the vendor's own listener, added after the conversion, files what it is handed
            $converted->addListener(new class($normalize) extends AbstractStreamListener {
                /** @var list<TokenUsageInterface> */
                private array $pending = [];

                /**
                 * @param \Closure(TokenUsageInterface): TokenUsage $normalize
                 */
                public function __construct(private readonly \Closure $normalize)
                {
                }

                public function onDelta(DeltaEvent $event): void
                {
                    $delta = $event->getDelta();
                    if (!$delta instanceof TokenUsageInterface) {
                        return;
                    }

                    $this->pending[] = $delta;
                    if (null === $delta->getCompletionTokens()) {
                        // nothing in its place: skipping it would still let the next listener file it
                        $event->setDelta((static fn (): \Generator => yield from [])());

                        return;
                    }

                    $event->setDelta(($this->normalize)(new TokenUsageAggregation($this->pending)));
                    $this->pending = [];
                }

                // a stream that ended before its output was counted still read its input
                public function onComplete(CompleteEvent $event): void
                {
                    if ([] !== $this->pending) {
                        $event->getMetadata()->add('token_usage', ($this->normalize)(new TokenUsageAggregation($this->pending)));
                        $this->pending = [];
                    }
                }
            });
        }

        return $converted;
    }

    public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface
    {
        $extractor = $this->converter->getTokenUsageExtractor();
        if (null === $extractor) {
            return null;
        }

        return new class($extractor, $this->normalize) implements TokenUsageExtractorInterface {
            /**
             * @param \Closure(TokenUsageInterface): TokenUsage $normalize
             */
            public function __construct(private readonly TokenUsageExtractorInterface $extractor, private readonly \Closure $normalize)
            {
            }

            public function extract(RawResultInterface $rawResult, array $options = []): ?TokenUsageInterface
            {
                $usage = $this->extractor->extract($rawResult, $options);

                return null === $usage ? null : ($this->normalize)($usage);
            }
        };
    }
}
