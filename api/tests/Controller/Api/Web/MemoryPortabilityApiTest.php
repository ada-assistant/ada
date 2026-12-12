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

namespace App\Tests\Controller\Api\Web;

use App\Entity\Memory;
use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\MemorySource;
use App\Enum\PrivacyLevel;
use App\Factory\UserFactory;
use App\Repository\MemoryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class MemoryPortabilityApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private KernelBrowser $client;
    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->user = UserFactory::createOne();
        $this->client->loginUser($this->user);
    }

    public function testTheExportIsADownloadOfTheThemesAndTheInbox(): void
    {
        $this->theme($this->user, 'Voiture', ['Possède une Seat Ateca depuis 2021.']);
        $this->theme(UserFactory::createOne(), 'Secret', ['Someone else.']);
        $this->inbox('Travaille à Lyon.');

        $export = $this->api($this->client, 'GET', '/api/web/memory/export');
        $headers = $this->client->getResponse()->headers;

        self::assertSame(2, $export['version']);
        self::assertSame([['name' => 'Voiture', 'catch_all' => false, 'synthesis' => null, 'facts' => [['content' => 'Possède une Seat Ateca depuis 2021.', 'privacy' => 'public', 'topic' => 'Voiture', 'about' => null, 'observed_at' => '2026-11-05', 'derived' => false]]]], $export['themes']);
        self::assertSame(['Travaille à Lyon.'], array_column($export['inbox'], 'content'));
        self::assertSame(['extracted'], array_column($export['inbox'], 'source'));
        self::assertStringStartsWith('attachment; filename=ada-memory-', (string) $headers->get('Content-Disposition'));
        self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));
    }

    public function testAnImportEntersTheInboxAsPrivateWhateverTheFileSays(): void
    {
        $result = $this->api($this->client, 'POST', '/api/web/memory/import', [
            'version' => 1,
            'themes' => [
                ['name' => 'Voiture', 'facts' => [['content' => ' Possède une Seat Ateca. ', 'privacy' => 'public', 'observed_at' => '2026-11-05']]],
                ['name' => 'Other', 'catch_all' => true, 'facts' => [['content' => 'Aime le café.', 'observed_at' => '2999-01-01']]],
            ],
            'inbox' => [['content' => 'Travaille à Lyon.', 'topic' => 'Travail']],
        ]);

        self::assertSame(['imported' => 3, 'skipped' => 0], $result);
        $rows = $this->inboxRows();
        self::assertSame(['Possède une Seat Ateca.', 'Aime le café.', 'Travaille à Lyon.'], array_map(static fn (Memory $m): ?string => $m->getContent(), $rows));
        self::assertSame([PrivacyLevel::PRIVATE], array_values(array_unique(array_map(static fn (Memory $m): PrivacyLevel => $m->getPrivacy(), $rows), \SORT_REGULAR)));
        // a theme names the topic of its facts, the catch-all does not, and a day in the future is no day
        self::assertSame(['Voiture', null, 'Travail'], array_map(static fn (Memory $m): ?string => $m->getTopic(), $rows));
        self::assertSame([MemorySource::IMPORTED], array_values(array_unique(array_map(static fn (Memory $m): MemorySource => $m->getSource(), $rows), \SORT_REGULAR)));
        self::assertSame(['2026-11-05', null, null], array_map(static fn (Memory $m): ?string => $m->getObservedAt()?->format('Y-m-d'), $rows));
    }

    public function testWhatTheMemoryAlreadySaysAndWhatCannotBeAFactIsSkipped(): void
    {
        $this->theme($this->user, 'Voiture', ['Possède une Seat Ateca depuis 2021.']);
        $this->inbox('Travaille à Lyon.');

        $result = $this->api($this->client, 'POST', '/api/web/memory/import', ['version' => 1, 'themes' => [['name' => 'Voiture', 'facts' => [
            ['content' => 'possède une seat ateca depuis 2021.'],
            ['content' => 'Travaille à Lyon.'],
            ['content' => 'Nouveau.'],
            ['content' => 'Nouveau.'],
            ['content' => '   '],
            ['content' => str_repeat('a', 1001)],
            ['content' => ['not', 'a', 'string']],
            'not even an object',
        ]]]]);

        self::assertSame(['imported' => 1, 'skipped' => 7], $result);
    }

    public function testAReworkedFactAndALessPreciseOneAreSkippedButACorrectionIsNot(): void
    {
        $this->theme($this->user, 'Voiture', ['Possède une Golf de 2017 qui a 120 000 km.']);
        $this->theme($this->user, 'Goûts', ["N'aime pas le café."]);

        $result = $this->api($this->client, 'POST', '/api/web/memory/import', ['version' => 1, 'themes' => [['name' => 'Voiture', 'facts' => [
            ['content' => 'Possède une Golf de 2017.'],
            ['content' => 'Aime le café.'],
            ['content' => 'Possède une Seat Ateca.'],
        ]]]]);

        self::assertSame(['imported' => 2, 'skipped' => 1], $result);
        self::assertSame(['Aime le café.', 'Possède une Seat Ateca.'], array_map(static fn (Memory $m): ?string => $m->getContent(), $this->inboxRows()));
    }

    public function testAnExportGoesBackInUnchanged(): void
    {
        $this->theme($this->user, 'Voiture', ['Possède une Seat Ateca depuis 2021.']);
        $export = $this->api($this->client, 'GET', '/api/web/memory/export');

        $other = UserFactory::createOne();
        $this->client->loginUser($other);
        self::assertSame(['imported' => 1, 'skipped' => 0], $this->api($this->client, 'POST', '/api/web/memory/import', $export));
    }

    public function testAVersionTwoFileCarriesTheNoteAndTheSubjectsButAnImportIgnoresThem(): void
    {
        $theme = $this->theme($this->user, 'Voiture', ['Possède une Seat Ateca depuis 2021.', 'Roule en Seat le week-end.']);
        $theme->getFacts()->first()->setAbout('Seat Ateca');
        $theme->writeSummaries('Les voitures.', null)->writeSynthesis('Roule en Seat Ateca depuis 2021.', null);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $export = $this->api($this->client, 'GET', '/api/web/memory/export');

        self::assertSame('Roule en Seat Ateca depuis 2021.', $export['themes'][0]['synthesis']);
        self::assertSame(['Seat Ateca', null], array_column($export['themes'][0]['facts'], 'about'));

        // an import never writes a theme or a note: the facts enter the inbox, whatever the file says
        $this->client->loginUser(UserFactory::createOne());
        self::assertSame(['imported' => 2, 'skipped' => 0], $this->api($this->client, 'POST', '/api/web/memory/import', $export));
        self::assertCount(2, $this->inboxRows());
    }

    public function testANoteThatNoLongerDescribesItsFactsIsNotExported(): void
    {
        $theme = $this->theme($this->user, 'Voiture', ['Possède une Seat Ateca depuis 2021.']);
        $theme->writeSummaries('Les voitures.', null)->writeSynthesis('A note.', null);
        $theme->factsChanged(false);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        self::assertNull($this->api($this->client, 'GET', '/api/web/memory/export')['themes'][0]['synthesis']);
    }

    public function testAFileThatIsNotAnExportIsRefused(): void
    {
        foreach ([['version' => 3, 'themes' => []], ['themes' => []], ['version' => 1, 'themes' => 'x'], ['version' => 1, 'themes' => [['name' => 'A', 'facts' => 'x']]], []] as $file) {
            $problem = $this->api($this->client, 'POST', '/api/web/memory/import', $file);

            self::assertResponseStatusCodeSame(422);
            self::assertSame('invalid_memory_file', $problem['code']);
        }
        self::assertSame([], $this->inboxRows());
    }

    public function testTooManyFactsOrTooManyBytesAreRefused(): void
    {
        $facts = array_fill(0, 2001, ['content' => 'x']);
        $this->api($this->client, 'POST', '/api/web/memory/import', ['version' => 1, 'themes' => [['name' => 'A', 'facts' => $facts]]]);
        self::assertResponseStatusCodeSame(422);

        $problem = $this->api($this->client, 'POST', '/api/web/memory/import', ['version' => 1, 'themes' => [], 'padding' => str_repeat('a', 1_000_001)]);
        self::assertResponseStatusCodeSame(413);
        self::assertSame('file_too_large', $problem['code']);
        self::assertSame([], $this->inboxRows());
    }

    /**
     * @param list<string> $facts
     */
    private function theme(User $owner, string $name, array $facts): MemoryTheme
    {
        $theme = (new MemoryTheme())->setOwner($owner)->setName($name);
        foreach ($facts as $content) {
            $theme->addFact((new MemoryFact())->setContent($content)->setPrivacy(PrivacyLevel::PUBLIC)->setTopic($name)->setObservedAt(new \DateTimeImmutable('2026-11-05')));
        }
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($theme);
        $em->flush();

        return $theme;
    }

    private function inbox(string $content): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist((new Memory())->setOwner($this->user)->setContent($content));
        $em->flush();
    }

    /**
     * @return list<Memory>
     */
    private function inboxRows(): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(MemoryRepository::class)->findBy([], ['id' => 'ASC']);
    }
}
