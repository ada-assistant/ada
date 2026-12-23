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

namespace App\Tests\Notification;

use App\Entity\Notification;
use App\Factory\UserFactory;
use App\Notification\NotificationDispatcher;
use App\User\UserAdministration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The keys of web push are optional: without them, nothing that notifies may fail.
 */
#[ResetDatabase]
final class NoVapidKeysTest extends KernelTestCase
{
    private const array KEYS = ['VAPID_PUBLIC_KEY', 'VAPID_PRIVATE_KEY'];

    /** @var array<string, mixed> */
    private array $previous = [];

    protected function setUp(): void
    {
        foreach (self::KEYS as $key) {
            $this->previous[$key] = $_SERVER[$key];
            $_SERVER[$key] = $_ENV[$key] = '';
        }
    }

    protected function tearDown(): void
    {
        foreach (self::KEYS as $key) {
            $_SERVER[$key] = $_ENV[$key] = $this->previous[$key];
        }

        parent::tearDown();
    }

    public function testAnAccountIsCreatedAndNotified(): void
    {
        self::getContainer()->get(UserAdministration::class)->create('first@example.test');
        $user = UserFactory::createOne();

        self::getContainer()->get(NotificationDispatcher::class)->notify($user, 'Hello');

        self::assertSame(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Notification::class)->count(['owner' => $user->getId()]));
    }
}
