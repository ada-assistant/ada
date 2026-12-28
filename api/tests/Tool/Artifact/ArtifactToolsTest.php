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

namespace App\Tests\Tool\Artifact;

use App\Ai\Citation\CitationRegistry;
use App\Ai\ConversationContext;
use App\Ai\Streaming\TurnStepCollector;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ConfiguredTiers;
use App\Artifact\ArtifactWriter;
use App\Artifact\StorageQuota;
use App\Artifact\TurnArtifacts;
use App\Entity\Artifact;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\ArtifactAuthor;
use App\Enum\ArtifactType;
use App\Enum\PrivacyLevel;
use App\Factory\ConversationFactory;
use App\Factory\ProjectFactory;
use App\Factory\UserFactory;
use App\Http\AppUrl;
use App\Privacy\PrivacyPolicy;
use App\Repository\ArtifactPassageRepository;
use App\Repository\ArtifactRepository;
use App\Repository\ArtifactVersionRepository;
use App\Tool\Artifact\ArtifactCreateTool;
use App\Tool\Artifact\ArtifactListTool;
use App\Tool\Artifact\ArtifactReadTool;
use App\Tool\Artifact\ArtifactRewriteTool;
use App\Tool\Artifact\ArtifactSearchTool;
use App\Tool\Artifact\ArtifactUpdateTool;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ArtifactToolsTest extends KernelTestCase
{
    private User $owner;
    private Conversation $conversation;
    private TurnStepCollector $steps;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->owner = UserFactory::createOne();
        $this->conversation = ConversationFactory::createOne(['owner' => $this->owner]);
        $this->steps = new TurnStepCollector(new MockClock());
    }

    private function turn(string $privacy = 'private', ?Conversation $conversation = null): TurnArtifacts
    {
        $context = new ConversationContext();
        $context->set($conversation ?? $this->conversation);
        $tiers = new ConfiguredTiers(['default' => [
            'label' => 'Default', 'description' => '', 'platform' => 'p', 'model' => 'm',
            'options' => [], 'quota_multiplier' => 1.0, 'is_default' => true, 'reasoning' => null,
            'privacy' => $privacy, 'inline_memory' => true, 'vision' => false,
        ]]);

        return new TurnArtifacts($context, new PrivacyPolicy($context, new SubagentScope(), $tiers), self::getContainer()->get(ArtifactRepository::class), $this->steps, self::getContainer()->get(ArtifactPassageRepository::class));
    }

    private function writer(int $maxContentKb = 512): ArtifactWriter
    {
        return new ArtifactWriter(new StorageQuota($this->em), self::getContainer()->get(ArtifactVersionRepository::class), $this->em, $maxContentKb);
    }

    private function versions(): ArtifactVersionRepository
    {
        return self::getContainer()->get(ArtifactVersionRepository::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function create(string $type = 'document', string $content = "# Plan\n\nFirst line.\nSecond line.\n", string $privacy = 'private', ?Conversation $conversation = null, string $title = 'Plan'): array
    {
        return json_decode(new ArtifactCreateTool($this->turn($privacy, $conversation), $this->writer(), $this->em)->__invoke($type, $title, $content), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function stored(string $id): Artifact
    {
        $this->em->clear();

        return self::getContainer()->get(ArtifactRepository::class)->findOneBy(['uuid' => $id]) ?? self::fail('not stored');
    }

    public function testAnArtifactIsStoredAndShownByTheOpenStepWithoutItsContentGoingBackToTheModel(): void
    {
        $this->steps->begin(1, 1, 's');
        $this->steps->open('artifact_create', null);

        $output = $this->create();

        $artifact = $this->stored($output['id']);
        self::assertSame(ArtifactType::DOCUMENT, $artifact->getType());
        self::assertSame(1, $artifact->getCurrentVersion());
        self::assertSame(PrivacyLevel::PRIVATE, $artifact->getPrivacy());
        self::assertSame($this->conversation->getId(), $artifact->getConversation()?->getId());
        self::assertSame(['id' => $output['id'], 'version' => 1, 'type' => 'document', 'title' => 'Plan'], $this->steps->steps()[0]['artifact']);
        self::assertSame('shown_to_user', $output['status']);
        self::assertStringNotContainsString('First line', json_encode($output, \JSON_THROW_ON_ERROR));
    }

    public function testAnUnknownTypeIsRefusedBeforeAnythingIsStored(): void
    {
        try {
            $this->create('spreadsheet');
            self::fail('refused');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('"type"', $e->getMessage());
        }

        self::assertCount(0, self::getContainer()->get(ArtifactRepository::class)->findAll());
    }

    public function testACodeArtifactIsTitledByItsFileName(): void
    {
        $output = $this->create('code', "#!/bin/sh\necho ok\n", title: '../scripts/backup.sh');

        $artifact = $this->stored($output['id']);
        self::assertSame(ArtifactType::CODE, $artifact->getType());
        self::assertSame('backup.sh', $artifact->getTitle());
    }

    public function testACodeArtifactWithoutAKnownExtensionIsRefused(): void
    {
        foreach (['Backup script', 'backup.exe'] as $title) {
            try {
                $this->create('code', 'echo ok', title: $title);
                self::fail('refused');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('.sh', $e->getMessage());
            }
        }

        self::assertCount(0, self::getContainer()->get(ArtifactRepository::class)->findAll());
    }

    public function testARewriteCannotRenameACodeArtifactToSomethingElseThanAFile(): void
    {
        $id = $this->create('code', 'echo one', title: 'run.sh')['id'];
        $tool = new ArtifactRewriteTool($this->turn(), $this->writer(), $this->em);

        try {
            $tool->__invoke($id, 'echo two', 'The runner');
            self::fail('refused');
        } catch (\InvalidArgumentException) {
        }
        self::assertSame(1, $this->stored($id)->getCurrentVersion());

        $tool = new ArtifactRewriteTool($this->turn(), $this->writer(), $this->em);
        $tool->__invoke($id, 'echo two', 'start.sh');
        self::assertSame('start.sh', $this->stored($id)->getTitle());
    }

    public function testAnSvgArtifactIsOneSvgElement(): void
    {
        self::assertSame(1, $this->create('svg', '<svg viewBox="0 0 1 1"></svg>')['version']);

        $this->expectException(\InvalidArgumentException::class);
        $this->create('svg', '<html><svg></svg></html>');
    }

    public function testATargetedUpdateReplacesOnePassageAndKeepsTheEarlierVersion(): void
    {
        $id = $this->create()['id'];
        $this->steps->begin(1, 1, 's');
        $this->steps->open('artifact_update', null);

        $output = json_decode(new ArtifactUpdateTool($this->turn(), $this->writer(), $this->em)->__invoke($id, 'First line.', 'Opening line.'), true, flags: \JSON_THROW_ON_ERROR);

        $artifact = $this->stored($id);
        self::assertSame(2, $output['version']);
        self::assertSame("# Plan\n\nOpening line.\nSecond line.\n", $this->versions()->findVersion($artifact)?->getContent());
        self::assertSame("# Plan\n\nFirst line.\nSecond line.\n", $this->versions()->findVersion($artifact, 1)?->getContent());
        self::assertSame(2, $this->steps->steps()[0]['artifact']['version']);
    }

    public function testAnUpdateWhosePassageIsMissingOrAmbiguousChangesNothing(): void
    {
        $id = $this->create()['id'];
        $update = new ArtifactUpdateTool($this->turn(), $this->writer(), $this->em);

        foreach (['Third line.' => 'is not in the artifact', 'line.' => 'occurs 2 times'] as $old => $reason) {
            try {
                $update->__invoke($id, $old, 'x');
                self::fail('refused');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($reason, $e->getMessage());
            }
        }

        self::assertSame(1, $this->stored($id)->getCurrentVersion());
    }

    public function testARewriteReplacesEverythingAndMayRename(): void
    {
        $id = $this->create()['id'];

        new ArtifactRewriteTool($this->turn(), $this->writer(), $this->em)->__invoke($id, '# Other', 'Roadmap');

        $artifact = $this->stored($id);
        self::assertSame('Roadmap', $artifact->getTitle());
        self::assertSame('# Other', $this->versions()->findVersion($artifact)?->getContent());
    }

    public function testReadingGivesTheSourceInPagesAndSaysWhoEditedItLast(): void
    {
        $id = $this->create('document', str_repeat('é', 16_500))['id'];
        $this->writer()->revise($this->stored($id), str_repeat('é', 16_500).'!', ArtifactAuthor::USER);
        $read = new ArtifactReadTool($this->turn(), $this->versions());

        $first = json_decode($read->__invoke($id), true, flags: \JSON_THROW_ON_ERROR);
        $rest = json_decode($read->__invoke($id, 0, $first['next_offset']), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame('user', $first['last_edited_by']);
        self::assertSame(2, $first['version']);
        self::assertSame(16_000, mb_strlen($first['content']));
        self::assertSame(str_repeat('é', 500).'!', $rest['content']);
        self::assertArrayNotHasKey('next_offset', $rest);
    }

    public function testAPageOfDenseMarkupIsShortenedSoTheWayOnIsNeverCutOff(): void
    {
        // every character of it is two once encoded
        $source = str_repeat("\"\n", 15_000).'the end';
        $id = $this->create('html', $source)['id'];
        $read = new ArtifactReadTool($this->turn(), $this->versions());

        $whole = '';
        $offset = 0;
        do {
            $encoded = $read->__invoke($id, 0, $offset);
            self::assertLessThanOrEqual(20_000, mb_strlen($encoded));
            $page = json_decode($encoded, true, flags: \JSON_THROW_ON_ERROR);
            $whole .= $page['content'];
            $offset = $page['next_offset'] ?? null;
        } while (null !== $offset);

        self::assertSame($source, $whole);
    }

    public function testAPublicTierNeitherFindsNorListsAPrivateArtifact(): void
    {
        $private = $this->create()['id'];
        $public = $this->create(privacy: 'public')['id'];
        self::assertSame(PrivacyLevel::PUBLIC, $this->stored($public)->getPrivacy());

        $listed = json_decode(new ArtifactListTool($this->turn('public'))->__invoke(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([$public], array_column($listed['artifacts'], 'id'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No artifact has this id');
        new ArtifactReadTool($this->turn('public'), $this->versions())->__invoke($private);
    }

    public function testWhatAPrivateTierWritesMakesTheArtifactPrivate(): void
    {
        $id = $this->create(privacy: 'public')['id'];

        new ArtifactRewriteTool($this->turn('private'), $this->writer(), $this->em)->__invoke($id, '# With private facts');

        self::assertSame(PrivacyLevel::PRIVATE, $this->stored($id)->getPrivacy());
    }

    public function testSomeoneElsesArtifactDoesNotExist(): void
    {
        $id = $this->create()['id'];
        $other = ConversationFactory::createOne(['owner' => UserFactory::createOne()]);

        $this->expectException(\InvalidArgumentException::class);
        new ArtifactReadTool($this->turn(conversation: $other), $this->versions())->__invoke($id);
    }

    public function testATemporaryConversationSeesItsOwnArtifactsAndNobodyElseSeesThem(): void
    {
        $kept = $this->create()['id'];
        $temporary = ConversationFactory::createOne(['owner' => $this->owner, 'temporary' => true]);
        $made = $this->create(conversation: $temporary)['id'];

        $inside = json_decode(new ArtifactListTool($this->turn(conversation: $temporary))->__invoke(), true, flags: \JSON_THROW_ON_ERROR);
        $outside = json_decode(new ArtifactListTool($this->turn())->__invoke(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame([$made], array_column($inside['artifacts'], 'id'));
        self::assertSame([$kept], array_column($outside['artifacts'], 'id'));
    }

    public function testTheListIsFilteredByTitle(): void
    {
        $this->create();
        $turn = $this->turn();
        new ArtifactCreateTool($turn, $this->writer(), $this->em)->__invoke('html', 'Budget 100%', '<p>x</p>');

        $found = json_decode(new ArtifactListTool($turn)->__invoke('budget 100%'), true, flags: \JSON_THROW_ON_ERROR);
        $none = json_decode(new ArtifactListTool($turn)->__invoke('100_'), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(['Budget 100%'], array_column($found['artifacts'], 'title'));
        self::assertSame([], $none['artifacts']);
    }

    public function testAContentOverTheLimitIsRefusedAndSaysSo(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('over the 1 kB');

        new ArtifactCreateTool($this->turn(), $this->writer(maxContentKb: 1), $this->em)->__invoke('document', 'Big', str_repeat('a', 2048));
    }

    /**
     * @return array{results: list<array<string, mixed>>, note: string}
     */
    private function search(string $query, string $privacy = 'private', ?Conversation $conversation = null, int $limit = 6): array
    {
        return json_decode(new ArtifactSearchTool($this->turn($privacy, $conversation), new CitationRegistry(), self::getContainer()->get(AppUrl::class))->__invoke($query, $limit), true, flags: \JSON_THROW_ON_ERROR);
    }

    public function testTheLibraryIsSearchedByWordsAndAPassageSaysWhereToReadOn(): void
    {
        $source = "# Lease\n\n".str_repeat('The tenant keeps the garden tidy. ', 60)."\n\nThe deposit is refunded within sixty days.\n";
        $id = $this->create(content: $source, title: 'Lease')['id'];
        $this->create('html', '<p>The deposit of a page is never searched.</p>', title: 'Page');

        $found = $this->search('deposit refunded');

        self::assertCount(1, $found['results']);
        $result = $found['results'][0];
        self::assertSame([$id, 'Lease', 'document', '[1]'], [$result['id'], $result['title'], $result['type'], $result['ref']]);
        self::assertStringContainsString('refunded within sixty days', $result['text']);
        self::assertGreaterThan(0, $result['offset']);

        $read = json_decode(new ArtifactReadTool($this->turn(), $this->versions())->__invoke($id, 0, $result['offset']), true, flags: \JSON_THROW_ON_ERROR);
        self::assertStringStartsWith($result['text'], ltrim($read['content']));
    }

    public function testSeveralPassagesOfOneDocumentAreOneSourceToCite(): void
    {
        $this->create(content: str_repeat('The deposit is due in March. ', 120), title: 'Lease');
        $tool = new ArtifactSearchTool($this->turn(), new CitationRegistry(), self::getContainer()->get(AppUrl::class));

        $found = json_decode($tool('deposit'), true, flags: \JSON_THROW_ON_ERROR);

        self::assertGreaterThan(1, \count($found['results']));
        self::assertSame(['[1]'], array_values(array_unique(array_column($found['results'], 'ref'))));
        $sources = $tool->getSourceCollection()->all();
        self::assertCount(1, $sources);
        self::assertSame('Lease', $sources[0]->getName());
        self::assertStringEndsWith('/library/'.$found['results'][0]['id'], $sources[0]->getReference());
    }

    public function testASearchThatFindsNothingSaysToTryOtherWords(): void
    {
        $this->create();

        $found = $this->search('mortgage');

        self::assertSame([], $found['results']);
        self::assertStringContainsString('Try others', $found['note']);
    }

    public function testAPublicTierSearchesOnlyWhatIsPublic(): void
    {
        $this->create(content: 'The salary is private.');
        $public = $this->create(content: 'The salary grid is public.', privacy: 'public')['id'];

        $found = $this->search('salary', 'public');

        self::assertSame([$public], array_column($found['results'], 'id'));
        self::assertStringContainsString('private is not searched', $found['note']);
        self::assertCount(2, $this->search('salary')['results']);
    }

    public function testNobodySearchesSomeoneElsesLibraryNorWhatATemporaryConversationMade(): void
    {
        $this->create(content: 'The salary is mine.');
        $this->create(content: 'The salary of a temporary chat.', conversation: ConversationFactory::createOne(['owner' => $this->owner, 'temporary' => true]));
        $other = ConversationFactory::createOne(['owner' => UserFactory::createOne()]);

        self::assertSame([], $this->search('salary', conversation: $other)['results']);
        self::assertCount(1, $this->search('salary')['results']);
    }

    public function testThePassagesOfTheProjectOfTheConversationComeFirst(): void
    {
        $inProject = ConversationFactory::createOne(['owner' => $this->owner, 'project' => ProjectFactory::createOne(['owner' => $this->owner])]);
        $project = $this->create(content: 'The budget of the project.', conversation: $inProject)['id'];
        $library = $this->create(content: 'The budget and its forecast.')['id'];

        self::assertSame([$library, $project], array_column($this->search('budget forecast')['results'], 'id'));
        self::assertSame([$project, $library], array_column($this->search('budget forecast', conversation: $inProject)['results'], 'id'));
        self::assertSame([$project], array_column($this->search('budget forecast', conversation: $inProject, limit: 1)['results'], 'id'));
    }

    public function testAnImportedDocumentIsReadAndSearchedButNeverWrittenByTheAssistant(): void
    {
        $artifact = $this->writer()->import($this->owner, 'contract.pdf', 'The notice period is ninety days.', 'application/pdf', 1200, true);
        $this->em->persist($artifact);
        $this->em->flush();
        $id = $artifact->getUuid()->toRfc4122();

        self::assertSame(['upload'], array_column($this->search('notice')['results'], 'type'));
        $read = json_decode(new ArtifactReadTool($this->turn(), $this->versions())->__invoke($id), true, flags: \JSON_THROW_ON_ERROR);
        self::assertStringContainsString('beginning only', $read['import_note']);

        try {
            $this->create('upload');
            self::fail('refused');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('"type"', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be changed');
        new ArtifactRewriteTool($this->turn(), $this->writer(), $this->em)->__invoke($id, '# Mine now');
    }
}
