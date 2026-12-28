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

namespace App\Tests\Repository;

use App\Artifact\ArtifactWriter;
use App\Entity\ArtifactPassage;
use App\Entity\User;
use App\Enum\ArtifactAuthor;
use App\Enum\ArtifactType;
use App\Enum\PrivacyLevel;
use App\Factory\ConversationFactory;
use App\Factory\ProjectFactory;
use App\Factory\UserFactory;
use App\Repository\ArtifactPassageRepository;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

// the search is written twice, for PostgreSQL and for the SQLite of the suite: both must answer the same
#[ResetDatabase]
#[Group('postgres')]
final class ArtifactPassageRepositoryTest extends KernelTestCase
{
    private const array BOTH = [PrivacyLevel::PUBLIC, PrivacyLevel::PRIVATE];

    private User $owner;

    protected function setUp(): void
    {
        $this->owner = UserFactory::createOne();
    }

    /**
     * @param array<string, mixed> $conversation the conversation it is made in, when it matters
     */
    private function write(string $title, string $content, ?User $owner = null, PrivacyLevel $privacy = PrivacyLevel::PRIVATE, array $conversation = []): void
    {
        self::getContainer()->get(ArtifactWriter::class)->create(
            $owner ?? $this->owner,
            ArtifactType::DOCUMENT,
            $title,
            $content,
            ArtifactAuthor::ASSISTANT,
            $privacy,
            [] === $conversation ? null : ConversationFactory::createOne(['owner' => $owner ?? $this->owner] + $conversation),
        );
    }

    /**
     * @param list<PrivacyLevel> $levels
     *
     * @return list<string>
     */
    private function titles(string $query, array $levels = self::BOTH, ?User $owner = null, int $limit = 10): array
    {
        return array_map(
            static fn (ArtifactPassage $passage): string => $passage->getArtifact()->getTitle(),
            self::getContainer()->get(ArtifactPassageRepository::class)->search($owner ?? $this->owner, $levels, $query, null, $limit),
        );
    }

    public function testAWordIsFoundFromItsStartWhateverItsCase(): void
    {
        $this->write('Lease', 'Both Contracts end in June.');
        $this->write('Recipe', 'Flour, eggs and sugar.');

        self::assertSame(['Lease'], $this->titles('contract'));
        self::assertSame(['Lease'], $this->titles('CONTRACTS june'));
        self::assertSame([], $this->titles('mortgage'));
    }

    public function testAnyWordFindsAPassageAndThePassageHoldingMoreOfThemComesFirst(): void
    {
        $this->write('One word', 'The budget of the year.');
        $this->write('Two words', 'The budget and its forecast.');
        $this->write('None', 'Nothing to see.');

        self::assertSame(['Two words', 'One word'], $this->titles('budget forecast'));
        self::assertSame(['Two words'], $this->titles('budget forecast', limit: 1));
    }

    public function testWhatAQueryHoldsBesidesWordsIsIgnored(): void
    {
        $this->write('Lease', "The tenant's deposit: 100% refunded.");

        self::assertSame(['Lease'], $this->titles("deposit' | & ! ( ) :* <-> \\ %"));
        self::assertSame([], $this->titles('& | !'));
        self::assertSame([], $this->titles(''));
    }

    public function testAccentedWordsAreWords(): void
    {
        $this->write('Bail', 'Le préavis est de trois mois.');

        self::assertSame(['Bail'], $this->titles('préavis'));
    }

    public function testOnlyTheOwnersReadableAndLastingArtifactsAreSearched(): void
    {
        $this->write('Private', 'The salary of the owner.');
        $this->write('Public', 'The salary grid.', privacy: PrivacyLevel::PUBLIC);
        $this->write('Temporary', 'The salary of a temporary chat.', conversation: ['temporary' => true]);
        $other = UserFactory::createOne();
        $this->write('Theirs', 'The salary of someone else.', $other);

        self::assertEqualsCanonicalizing(['Private', 'Public'], $this->titles('salary'));
        self::assertSame(['Public'], $this->titles('salary', [PrivacyLevel::PUBLIC]));
        self::assertSame(['Theirs'], $this->titles('salary', owner: $other));
    }

    public function testTheArtifactsOfAProjectComeFirstWhenItIsAsked(): void
    {
        $project = ProjectFactory::createOne(['owner' => $this->owner]);
        $this->write('In the project', 'The budget of the project.', conversation: ['project' => $project]);
        $this->write('In the library', 'The budget and its forecast.');

        $titles = array_map(
            static fn (ArtifactPassage $passage): string => $passage->getArtifact()->getTitle(),
            self::getContainer()->get(ArtifactPassageRepository::class)->search($this->owner, self::BOTH, 'budget forecast', $project, 10),
        );

        self::assertSame(['In the project', 'In the library'], $titles);
        self::assertSame(['In the library', 'In the project'], $this->titles('budget forecast'));
    }
}
