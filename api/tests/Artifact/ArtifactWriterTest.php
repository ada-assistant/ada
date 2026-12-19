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

namespace App\Tests\Artifact;

use App\Artifact\ArtifactRefused;
use App\Artifact\ArtifactWriter;
use App\Entity\GeneratedMedia;
use App\Entity\User;
use App\Enum\ArtifactAuthor;
use App\Enum\ArtifactType;
use App\Enum\MediaKind;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\Repository\ArtifactRepository;
use App\Repository\ArtifactVersionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ArtifactWriterTest extends KernelTestCase
{
    private User $owner;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->owner = UserFactory::createOne();
    }

    private function writer(int $maxVersions = 50, int $maxStorageMb = 500): ArtifactWriter
    {
        return new ArtifactWriter(self::getContainer()->get(ArtifactRepository::class), $this->versions(), $this->em, 512, $maxVersions, $maxStorageMb);
    }

    private function versions(): ArtifactVersionRepository
    {
        return self::getContainer()->get(ArtifactVersionRepository::class);
    }

    public function testWritingTheSameContentAgainIsNotANewVersion(): void
    {
        $artifact = $this->writer()->create($this->owner, ArtifactType::DOCUMENT, 'Note', "a\r\nb", ArtifactAuthor::ASSISTANT);

        $version = $this->writer()->revise($artifact, "a\nb", ArtifactAuthor::USER);

        self::assertSame(1, $version->getNumber());
        self::assertSame("a\nb", $version->getContent());
        self::assertSame(3, $artifact->getByteSize());
    }

    public function testOnlyTheNewestVersionsAreKeptAndTheOldOnesGiveTheirBytesBack(): void
    {
        $writer = $this->writer(maxVersions: 2);
        $artifact = $writer->create($this->owner, ArtifactType::DOCUMENT, 'Note', 'one', ArtifactAuthor::ASSISTANT);
        $writer->revise($artifact, 'two!', ArtifactAuthor::ASSISTANT);
        $writer->revise($artifact, 'three', ArtifactAuthor::USER);

        self::assertSame([3, 2], array_column($this->versions()->summaries($artifact), 'number'));
        self::assertSame(\strlen('two!three'), $artifact->getByteSize());
    }

    public function testRestoringAVersionWritesItAgainOnTop(): void
    {
        $writer = $this->writer();
        $artifact = $writer->create($this->owner, ArtifactType::DOCUMENT, 'Note', 'one', ArtifactAuthor::ASSISTANT);
        $writer->revise($artifact, 'two', ArtifactAuthor::ASSISTANT);

        $restored = $writer->restore($artifact, 1);

        self::assertSame(3, $restored->getNumber());
        self::assertSame('one', $restored->getContent());
        self::assertSame(ArtifactAuthor::USER, $restored->getAuthor());
        self::assertSame('two', $this->versions()->findVersion($artifact, 2)?->getContent());
    }

    public function testAVersionThatIsGoneCannotBeRestored(): void
    {
        $artifact = $this->writer()->create($this->owner, ArtifactType::DOCUMENT, 'Note', 'one', ArtifactAuthor::ASSISTANT);

        try {
            $this->writer()->restore($artifact, 7);
            self::fail('refused');
        } catch (ArtifactRefused $e) {
            self::assertSame(ArtifactRefused::UNKNOWN_VERSION, $e->reason);
        }
    }

    public function testTheStorageQuotaCountsGeneratedFilesToo(): void
    {
        $this->em->persist(new GeneratedMedia($this->owner, ConversationFactory::createOne(['owner' => $this->owner]), MediaKind::Image, 'image/png', 1024 * 1024 - 2, 'p', 'm'));
        $this->em->flush();
        $writer = $this->writer(maxStorageMb: 1);

        $artifact = $writer->create($this->owner, ArtifactType::DOCUMENT, 'Note', 'ab', ArtifactAuthor::ASSISTANT);

        try {
            $writer->revise($artifact, 'abc', ArtifactAuthor::ASSISTANT);
            self::fail('refused');
        } catch (ArtifactRefused $e) {
            self::assertSame(ArtifactRefused::STORAGE_FULL, $e->reason);
        }
        // someone else's space is their own
        self::assertSame(1, $writer->create(UserFactory::createOne(), ArtifactType::DOCUMENT, 'Note', 'abc', ArtifactAuthor::ASSISTANT)->getCurrentVersion());
    }

    public function testAnEmptyContentIsRefused(): void
    {
        $this->expectException(ArtifactRefused::class);

        $this->writer()->create($this->owner, ArtifactType::HTML, 'Page', "  \n", ArtifactAuthor::ASSISTANT);
    }
}
