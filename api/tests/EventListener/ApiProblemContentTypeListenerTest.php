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

namespace App\Tests\EventListener;

use App\EventListener\ApiProblemContentTypeListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ApiProblemContentTypeListenerTest extends TestCase
{
    public function testAnErrorRenderedForAnApiPathBecomesProblemJson(): void
    {
        self::assertSame('application/problem+json', $this->contentTypeAfter('/api/web/x', ['exception' => new \RuntimeException()], 404));
    }

    public function testASuccessfulResponseIsLeftAlone(): void
    {
        self::assertSame('application/json', $this->contentTypeAfter('/api/web/x', ['exception' => new \RuntimeException()], 200));
    }

    public function testAnErrorBuiltByHandIsLeftAlone(): void
    {
        self::assertSame('application/json', $this->contentTypeAfter('/api/cli/device/token', [], 400));
    }

    public function testAnErrorOutsideTheApiIsLeftAlone(): void
    {
        self::assertSame('application/json', $this->contentTypeAfter('/webhooks/x', ['exception' => new \RuntimeException()], 400));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function contentTypeAfter(string $path, array $attributes, int $status): ?string
    {
        $request = Request::create($path);
        $request->attributes->add($attributes);
        $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::SUB_REQUEST, new JsonResponse([], $status));

        (new ApiProblemContentTypeListener())->onKernelResponse($event);

        return $event->getResponse()->headers->get('Content-Type');
    }
}
