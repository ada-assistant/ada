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

namespace App\Tests\Memory;

use App\Entity\Conversation;
use App\Entity\Memory;
use App\Entity\MemoryFact;
use App\Entity\MemoryFactArchive;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\ArchiveReason;
use App\Enum\ConversationSurface;
use App\Enum\MemorySource;
use App\Enum\PrivacyLevel;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\Memory\ConversationWindow;
use App\Memory\FactArchiver;
use App\Memory\MemoryDreamer;
use App\Memory\MemoryLlm;
use App\Memory\TranscriptRenderer;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The model proposes, PHP disposes: whatever it says, only what the user's own words or the stored
 * facts back reaches the inbox, and nothing is ever deleted outright.
 */
#[ResetDatabase]
final class MemoryDreamerTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private User $user;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->user = UserFactory::createOne();
    }

    /**
     * @param list<array<string, mixed>>|null                                              $plan
     * @param list<array{conversations: array<string, string>, facts: array<int, string>}> $shown what the model was shown, call by call
     */
    private function dreamer(?array $plan, array &$shown = [], int $max = 15): MemoryDreamer
    {
        $llm = $this->createStub(MemoryLlm::class);
        $llm->method('dream')->willReturnCallback(static function (array $conversations, array $facts) use ($plan, &$shown): ?array {
            $shown[] = ['conversations' => $conversations, 'facts' => $facts];

            return $plan;
        });

        $container = self::getContainer();

        return new MemoryDreamer(
            $llm,
            $container->get(ConversationRepository::class),
            new ConversationWindow($container->get(ChatMessageRepository::class), new TranscriptRenderer()),
            $container->get(MemoryThemeRepository::class),
            $container->get(MemoryRepository::class),
            $container->get(UserRepository::class),
            new FactArchiver($this->em),
            $this->em,
            $max,
        );
    }

    private function conversation(string $userSays, string $when = '-1 day', bool $temporary = false): Conversation
    {
        $conversation = ConversationFactory::createOne(['owner' => $this->user, 'temporary' => $temporary]);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'role' => 'user', 'content' => $userSays]);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'role' => 'assistant', 'content' => 'Noted.']);
        $conversation->markActivity(new \DateTimeImmutable($when));
        $this->em->flush();

        return $conversation;
    }

    /**
     * @param list<string> $facts
     */
    private function theme(array $facts, string $name = 'Voiture'): MemoryTheme
    {
        $theme = (new MemoryTheme())->setOwner($this->em->getReference(User::class, $this->user->getId()))->setName($name);

        foreach ($facts as $content) {
            $theme->addFact((new MemoryFact())->setContent($content)->setTopic($name));
        }

        $this->em->persist($theme);
        $this->em->flush();

        return $theme;
    }

    private function id(MemoryTheme $theme, int $position): int
    {
        return (int) $theme->getFacts()->toArray()[$position]->getId();
    }

    /** @return list<Memory> */
    private function inbox(): array
    {
        $this->em->clear();

        return self::getContainer()->get(MemoryRepository::class)->findBy([], ['id' => 'ASC']);
    }

    public function testAFactTheExtractionMissedEntersTheInboxTiedToItsConversation(): void
    {
        $conversation = $this->conversation('Je cours le dimanche matin avec mon frère depuis 2022');

        $report = $this->dreamer([['op' => 'add', 'text' => 'Court le dimanche matin avec son frère depuis 2022', 'from' => 'c1']])->dream($this->user);

        self::assertSame(1, $report['added']);
        self::assertSame(1, $report['conversations']);
        $rows = $this->inbox();
        self::assertCount(1, $rows);
        self::assertSame('Court le dimanche matin avec son frère depuis 2022', $rows[0]->getContent());
        self::assertSame(MemorySource::EXTRACTED, $rows[0]->getSource());
        self::assertSame($conversation->getId(), $rows[0]->getConversation()?->getId());
        self::assertSame(PrivacyLevel::PRIVATE, $rows[0]->getPrivacy());
    }

    public function testACorrectionWritesTheNewFactAndArchivesTheOldOneAsReplaced(): void
    {
        $theme = $this->theme(['Possède une Golf de 2017']);
        $this->conversation('Je roule en Seat Ateca maintenant, j’ai vendu ma Golf de 2017');

        $report = $this->dreamer([['op' => 'correct', 'id' => $this->id($theme, 0), 'text' => 'Possède une Seat Ateca, après avoir vendu sa Golf de 2017', 'from' => 'c1']])->dream($this->user);

        self::assertSame(1, $report['corrected']);
        self::assertSame(['Possède une Seat Ateca, après avoir vendu sa Golf de 2017'], array_map(static fn (Memory $m): ?string => $m->getContent(), $this->inbox()));
        $archive = $this->em->getRepository(MemoryFactArchive::class)->findAll();
        self::assertCount(1, $archive);
        self::assertSame('Possède une Golf de 2017', $archive[0]->getContent());
        self::assertSame(ArchiveReason::SUPERSEDED, $archive[0]->getReason());
        self::assertSame(0, $this->em->getRepository(MemoryFact::class)->count([]));
    }

    public function testAPatternNeedsThreeFactsAndIsMarkedAsInferred(): void
    {
        $theme = $this->theme(['Court le dimanche matin', 'Court un semi-marathon en avril', 'S’entraîne trois fois par semaine'], 'Sport');
        $this->conversation('Je cours encore ce week-end');
        $ids = array_map(fn (int $i): int => $this->id($theme, $i), [0, 1, 2]);

        $report = $this->dreamer([
            ['op' => 'pattern', 'text' => 'Semble faire de la course à pied une habitude régulière', 'ids' => $ids],
            ['op' => 'pattern', 'text' => 'Semble très sportif', 'ids' => [$ids[0], $ids[1]]],
        ])->dream($this->user);

        self::assertSame(1, $report['patterns']);
        self::assertSame(1, $report['refused']);
        $rows = $this->inbox();
        self::assertCount(1, $rows);
        self::assertSame(MemorySource::DREAMED, $rows[0]->getSource());
        self::assertSame('Sport', $rows[0]->getTopic());
        self::assertNull($rows[0]->getConversation());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refusedProposals(): iterable
    {
        yield 'a number the user never wrote' => [['op' => 'add', 'text' => 'Court depuis 2019', 'from' => 'c1']];
        yield 'a conversation that was not read' => [['op' => 'add', 'text' => 'Court le dimanche', 'from' => 'c9']];
        yield 'a search in progress' => [['op' => 'add', 'text' => 'Cherche des chaussures de course', 'from' => 'c1']];
        yield 'an empty fact' => [['op' => 'add', 'text' => '', 'from' => 'c1']];
        yield 'a fact too long' => [['op' => 'add', 'text' => 'x', 'from' => 'c1']];
        yield 'what the memory already holds' => [['op' => 'add', 'text' => 'Possède une Golf de 2017', 'from' => 'c1']];
        yield 'the correction of a fact of nobody' => [['op' => 'correct', 'id' => 999_999, 'text' => 'Court le dimanche', 'from' => 'c1']];
        yield 'a correction that says the same' => [['op' => 'correct', 'id' => 'FIRST', 'text' => 'Possède une Golf de 2017.', 'from' => 'c1']];
        yield 'a correction about something else' => [['op' => 'correct', 'id' => 'FIRST', 'text' => 'Habite à Nantes', 'from' => 'c1']];
        yield 'a pattern with a fact of nobody' => [['op' => 'pattern', 'text' => 'Semble aimer rouler', 'ids' => ['FIRST', 999_998, 999_999]]];
    }

    /**
     * @param array<string, mixed> $op
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedProposals')]
    public function testAProposalTheUsersWordsAndTheFactsDoNotBackIsRefusedAndNothingIsWritten(array $op): void
    {
        $theme = $this->theme(['Possède une Golf de 2017', 'Roule beaucoup', 'Aime conduire']);
        $this->conversation('Je cours le dimanche matin');
        $first = $this->id($theme, 0);
        $json = json_encode($op, \JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $op */
        $op = json_decode(str_replace('"FIRST"', (string) $first, $json), true);
        if ('x' === ($op['text'] ?? null)) {
            $op['text'] = str_repeat('Court. ', 100);
        }

        $report = $this->dreamer([$op])->dream($this->user);

        self::assertSame(1, $report['refused']);
        self::assertSame(0, $report['added'] + $report['corrected'] + $report['patterns']);
        self::assertSame([], $this->inbox());
        self::assertSame(3, $this->em->getRepository(MemoryFact::class)->count([]));
        self::assertSame(0, $this->em->getRepository(MemoryFactArchive::class)->count([]));
    }

    public function testAPlanThatCannotBeReadWritesNothingAndLeavesTheConversationsToBeReadAgain(): void
    {
        $this->conversation('Je cours le dimanche matin');

        $report = $this->dreamer(null)->dream($this->user);

        self::assertSame(1, $report['calls']);
        self::assertSame([], $this->inbox());
        self::assertNull($this->em->find(User::class, $this->user->getId())?->getLastDreamAt());
    }

    public function testAnAnswerThatWasReadMarksTheWorkEvenWhenItProposedNothing(): void
    {
        $this->conversation('Je cours le dimanche matin');

        $this->dreamer([])->dream($this->user);
        $this->em->clear();

        self::assertNotNull($this->em->find(User::class, $this->user->getId())?->getLastDreamAt());
    }

    public function testOnlyConversationsSinceTheLastReflectionAreReadUnlessFull(): void
    {
        $this->conversation('Vieille conversation', '-10 days');
        $this->conversation('Conversation récente', '-1 day');
        self::getContainer()->get(UserRepository::class)->markDreamed((int) $this->user->getId(), new \DateTimeImmutable('-3 days'));
        $this->em->clear();
        $user = $this->em->find(User::class, $this->user->getId());
        $shown = [];

        $this->dreamer([], $shown)->dream($user);
        self::assertCount(1, $shown[0]['conversations']);
        self::assertStringContainsString('Conversation récente', (string) array_first($shown[0]['conversations']));

        $shown = [];
        $this->dreamer([], $shown)->dream($user, full: true);
        self::assertCount(2, $shown[0]['conversations']);
    }

    public function testTemporaryAndCliConversationsAreNeverRead(): void
    {
        $this->conversation('Conversation temporaire', temporary: true);
        $cli = $this->conversation('Conversation du terminal');
        $cli->setSurface(ConversationSurface::CLI);
        $this->em->flush();
        $shown = [];

        $report = $this->dreamer([], $shown)->dream($this->user);

        self::assertSame(0, $report['conversations']);
        self::assertSame([], $shown);
    }

    public function testNoConversationMeansNoCall(): void
    {
        $report = $this->dreamer([['op' => 'add', 'text' => 'x', 'from' => 'c1']])->dream($this->user);

        self::assertSame(0, $report['calls']);
    }

    public function testNoMoreThanTheCapOfEachKindIsKept(): void
    {
        $this->conversation('Je cours, je nage, je lis');
        $plan = array_map(static fn (string $hobby): array => ['op' => 'add', 'text' => 'Pratique '.$hobby, 'from' => 'c1'], ['le tennis', 'la natation', 'le yoga', 'la lecture', 'le piano', 'la peinture', 'la randonnée', 'le judo', 'la voile', 'le surf', 'le théâtre', 'le chant']);

        $report = $this->dreamer($plan)->dream($this->user);

        self::assertSame(10, $report['added']);
        self::assertSame(2, $report['refused']);
    }

    public function testADryRunReportsThePlanAndWritesNothing(): void
    {
        $theme = $this->theme(['Possède une Golf de 2017']);
        $this->conversation('Je roule en Seat Ateca maintenant');
        $first = $this->id($theme, 0);

        $report = $this->dreamer([['op' => 'correct', 'id' => $first, 'text' => 'Possède une Seat Ateca', 'from' => 'c1']])->dream($this->user, dryRun: true);

        self::assertSame([['op' => 'correct', 'text' => 'Possède une Seat Ateca', 'replaces' => 'Possède une Golf de 2017', 'from' => 'c1']], $report['plan']);
        self::assertSame([], $this->inbox());
        self::assertSame(1, $this->em->getRepository(MemoryFact::class)->count([]));
        self::assertSame(0, $this->em->getRepository(MemoryFactArchive::class)->count([]));
        self::assertNull($this->em->find(User::class, $this->user->getId())?->getLastDreamAt());
    }

    public function testTheModelIsShownTheFactsWithTheirThemeAndId(): void
    {
        $theme = $this->theme(['Possède une Golf de 2017']);
        $this->conversation('Je roule en Seat');
        $shown = [];

        $this->dreamer([], $shown)->dream($this->user);

        self::assertStringStartsWith('Voiture — ', $shown[0]['facts'][$this->id($theme, 0)]);
        self::assertStringContainsString('Possède une Golf de 2017', $shown[0]['facts'][$this->id($theme, 0)]);
    }
}
