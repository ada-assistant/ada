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

namespace App\Tests\Media;

use App\Entity\Conversation;
use App\Entity\GeneratedMedia;
use App\Entity\User;
use App\Enum\MediaKind;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\Media\GeneratedMediaStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The SQL foreign keys cascade silently: only an ORM removal tells the cleaner to drop the file.
 */
#[ResetDatabase]
final class GeneratedMediaCleanupTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private GeneratedMediaStorage $storage;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->storage = self::getContainer()->get(GeneratedMediaStorage::class);
    }

    private function storedImage(User $owner, Conversation $conversation): GeneratedMedia
    {
        $image = new GeneratedMedia($owner, $conversation, MediaKind::Image, 'image/png', 3, 'a cat', 'flux');
        $this->em->persist($image);
        $this->em->flush();
        $this->storage->write($image, 'png');

        return $image;
    }

    public function testRemovingAConversationLeavesItsImagesToTheirOwner(): void
    {
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $image = $this->storedImage($user, $conversation);
        $path = $this->storage->path($image);

        // a delete request starts from a fresh identity map
        $this->em->clear();
        $conversation = $this->em->getRepository(Conversation::class)->find($conversation->getId());

        $this->em->remove($conversation);
        $this->em->flush();

        self::assertFileExists($path);
        self::assertSame(1, $this->em->getRepository(GeneratedMedia::class)->count([]));
    }

    public function testRemovingAnImageDeletesItsFile(): void
    {
        $user = UserFactory::createOne();
        $image = $this->storedImage($user, ConversationFactory::createOne(['owner' => $user]));
        $path = $this->storage->path($image);
        self::assertFileExists($path);

        $this->em->remove($image);
        $this->em->flush();

        self::assertFileDoesNotExist($path);
    }

    public function testRemovingAUserDeletesTheFilesMadeForThem(): void
    {
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $image = $this->storedImage($user, $conversation);
        $path = $this->storage->path($image);

        $this->em->clear();
        $user = $this->em->getRepository(User::class)->find($user->getId());

        $this->em->remove($user);
        $this->em->flush();

        self::assertFileDoesNotExist($path);
    }
}
