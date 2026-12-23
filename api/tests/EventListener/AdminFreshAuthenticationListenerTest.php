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

use App\Api\Problem\ApiProblemException;
use App\EventListener\AdminFreshAuthenticationListener;
use App\Security\FreshAuthentication;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class AdminFreshAuthenticationListenerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function requests(): iterable
    {
        yield 'a write under the administration' => ['PATCH', '/api/web/admin/users/3', true];
        yield 'a write on its root' => ['POST', '/api/web/admin', true];
        yield 'a write whose path is percent-encoded' => ['DELETE', '/api/web/%61dmin/users/3', true];
        yield 'a read' => ['GET', '/api/web/admin/users', false];
        yield 'a write elsewhere' => ['POST', '/api/web/conversations', false];
        yield 'a path that only starts the same' => ['POST', '/api/web/administrative', false];
    }

    #[DataProvider('requests')]
    public function testOnlyAnAdministrationWriteNeedsFreshCredentials(string $method, string $path, bool $guarded): void
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn(false);
        $event = new ControllerEvent($this->createStub(HttpKernelInterface::class), static fn () => null, Request::create($path, $method), HttpKernelInterface::MAIN_REQUEST);

        try {
            (new AdminFreshAuthenticationListener(new FreshAuthentication($checker)))->onKernelController($event);
            self::assertFalse($guarded);
        } catch (ApiProblemException $e) {
            self::assertTrue($guarded);
            self::assertSame(FreshAuthentication::PROBLEM_CODE, $e->problemCode);
        }
    }
}
