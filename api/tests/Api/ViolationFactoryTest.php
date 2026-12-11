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

namespace App\Tests\Api;

use App\Api\ViolationFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ViolationFactoryTest extends TestCase
{
    public function testProbeDoesNothingWhenTheCheckPasses(): void
    {
        $called = false;

        $this->factory()->probe(static function () use (&$called): void {
            $called = true;
        }, 'url', 'feed.flash.invalid_feed');

        self::assertTrue($called);
    }

    public function testProbeRelaysTheFailureReasonInAnUnprocessableViolation(): void
    {
        try {
            $this->factory()->probe(static fn () => throw new \RuntimeException('connection refused'), 'url', 'feed.flash.invalid_feed');
            self::fail('A failing check must throw.');
        } catch (HttpException $e) {
            self::assertSame(422, $e->getStatusCode());
            $previous = $e->getPrevious();
            self::assertInstanceOf(ValidationFailedException::class, $previous);
            $violation = $previous->getViolations()->get(0);
            self::assertSame('url', $violation->getPropertyPath());
            self::assertSame('feed.flash.invalid_feed|connection refused', $violation->getMessage());
            self::assertSame(['reason' => 'connection refused'], $violation->getParameters());
        }
    }

    private function factory(): ViolationFactory
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id, array $parameters = []): string => $id.('' !== ($parameters['reason'] ?? '') ? '|'.$parameters['reason'] : ''));

        return new ViolationFactory($translator);
    }
}
