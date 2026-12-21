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

namespace App\Tests\Entity;

use App\Entity\Feed;
use App\Factory\FeedFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class FeedUrlEncryptionTest extends KernelTestCase
{
    public function testTheUrlOfAFeedIsStoredEncryptedAndReadBackInClear(): void
    {
        $feed = FeedFactory::createOne(['url' => 'https://example.com/private/token-123/feed.xml']);
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $raw = (string) $em->getConnection()->fetchOne('SELECT url FROM feed WHERE id = ?', [$feed->getId()]);
        self::assertStringStartsWith('v1:', $raw);
        self::assertStringNotContainsString('token-123', $raw);

        $em->clear();
        self::assertSame('https://example.com/private/token-123/feed.xml', $em->find(Feed::class, $feed->getId())?->getUrl());
    }
}
