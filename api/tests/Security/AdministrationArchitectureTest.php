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

namespace App\Tests\Security;

use App\Entity\User;
use App\EventListener\AdminFreshAuthenticationListener;
use App\Factory\ConversationFactory;
use App\Factory\ProjectFactory;
use App\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * What the administrator role must never become: a way into what an account holds.
 */
#[ResetDatabase]
final class AdministrationArchitectureTest extends KernelTestCase
{
    public function testAnAdministratorOwnsNothingOfSomeoneElse(): void
    {
        $admin = UserFactory::createOne(['roles' => [User::ROLE_ADMIN]]);
        $owner = UserFactory::createOne();
        $token = new UsernamePasswordToken($admin, 'main', $admin->getRoles());
        $decisions = self::getContainer()->get(AccessDecisionManagerInterface::class);

        self::assertFalse($decisions->decide($token, ['OWNER'], ProjectFactory::createOne(['owner' => $owner])));
        self::assertFalse($decisions->decide($token, ['OWNER'], ConversationFactory::createOne(['owner' => $owner])));
    }

    public function testNobodyCanSignInAsSomeoneElse(): void
    {
        self::assertStringNotContainsString('switch_user', (string) file_get_contents(self::getContainer()->getParameter('kernel.project_dir').'/config/packages/security.yaml'));
    }

    public function testEveryAdministrationRouteSitsUnderTheGuardedPrefix(): void
    {
        $guarded = 0;
        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            $controller = (string) $route->getDefault('_controller');
            $isAdminController = str_starts_with($controller, 'App\\Controller\\Api\\Web\\Admin\\');
            $isAdminPath = str_starts_with($route->getPath(), AdminFreshAuthenticationListener::PATH_PREFIX.'/');

            // access_control and the fresh-credentials listener both key on the path
            self::assertSame($isAdminController, $isAdminPath, $name);
            $guarded += (int) $isAdminPath;
        }

        self::assertGreaterThan(0, $guarded);
    }

    public function testNoAdministrationResourceCarriesASecret(): void
    {
        $resources = (new Finder())->files()->in(self::getContainer()->getParameter('kernel.project_dir').'/src/Api/Resource')->name('Admin*.php');
        self::assertGreaterThan(0, $resources->count());

        foreach ($resources as $file) {
            self::assertDoesNotMatchRegularExpression('/\$(password|secret|token|recoveryCodes?|apiKey|clientSecret)\b/i', $file->getContents(), $file->getFilename());
        }
    }
}
