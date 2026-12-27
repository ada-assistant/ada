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

use App\Entity\Conversation;
use App\Entity\Memory;
use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Factory\UserFactory;
use App\Memory\BulletList;
use App\Message\RefreshMemoryTheme;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class MemoryApiTest extends WebTestCase
{
    use WebApiTestTrait;

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();

        $this->api($client, 'GET', '/api/web/memory');

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheMemoryCarriesThemesTheInboxCountAndTheDisclosure(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $this->createTheme($user, 'Outdoors', "- Hikes\n- Skis");
        $this->createTheme(UserFactory::createOne(), 'Not mine', '- Secret');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist((new Memory())->setOwner($user)->setContent('Raw souvenir'));
        $em->flush();

        $data = $this->api($client, 'GET', '/api/web/memory');

        self::assertResponseIsSuccessful();
        self::assertSame(['Outdoors'], array_column($data['themes'], 'name'));
        self::assertSame(['Hikes', 'Skis'], array_column($data['themes'][0]['facts'], 'content'));
        self::assertSame('private', $data['themes'][0]['facts'][0]['privacy']);
        self::assertSame(1, $data['inbox_count']);
        self::assertContains($data['memory_privacy'], ['public', 'private']);
    }

    public function testAFactCarriesTheDayItWasLearnedAndAThemeItsPublicSummary(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $theme = $this->createTheme($user, 'Outdoors', "- Hikes\n- Skis");
        $theme->getFacts()->first()->setObservedAt(new \DateTimeImmutable('2026-01-15'));
        $theme->writeSummaries('Hikes and skis.', 'Hikes.');
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $data = $this->api($client, 'GET', '/api/web/memory')['themes'][0];

        self::assertStringStartsWith('2026-01-15', $data['facts'][0]['learned_at']);
        self::assertStringStartsWith(date('Y-m-d'), $data['facts'][1]['learned_at']);
        self::assertSame('Hikes.', $data['public_summary']);

        $data = $this->api($client, 'POST', '/api/web/memory/themes/'.$theme->getId().'/privacy', ['privacy' => 'private']);

        self::assertNull($data['public_summary']);
    }

    public function testAThemeIsCreatedWithPrivateFacts(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);

        $data = $this->api($client, 'POST', '/api/web/memory/themes', ['name' => ' Work ', 'content' => "- Uses Symfony\n- Lives in Lyon"]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('Work', $data['name']);
        self::assertSame(['private', 'private'], array_column($data['facts'], 'privacy'));
    }

    public function testAThemeNeedsAUniqueNameAndContent(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $this->createTheme($user, 'Work', '- Uses Symfony');

        $data = $this->api($client, 'POST', '/api/web/memory/themes', ['name' => 'work', 'content' => '- x']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['name'], array_column($data['violations'], 'propertyPath'));

        $data = $this->api($client, 'POST', '/api/web/memory/themes', ['name' => str_repeat('a', 101), 'content' => ' ']);
        self::assertResponseStatusCodeSame(422);
        self::assertEqualsCanonicalizing(['name', 'content'], array_column($data['violations'], 'propertyPath'));
    }

    public function testRenamingAThemeAcrossItselfIsNotAClash(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $theme = $this->createTheme($user, 'Work', '- a');
        $this->createTheme($user, 'Home', '- b');

        $this->api($client, 'PATCH', '/api/web/memory/themes/'.$theme->getId(), ['name' => 'WORK']);
        self::assertResponseIsSuccessful();

        $this->api($client, 'PATCH', '/api/web/memory/themes/'.$theme->getId(), ['name' => 'Home']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAThemeIsDeleted(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $theme = $this->createTheme($user, 'Work', '- a');
        $id = $theme->getId();

        $this->api($client, 'DELETE', '/api/web/memory/themes/'.$id);

        self::assertResponseStatusCodeSame(204);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        self::assertNull($em->find(MemoryTheme::class, $id));
    }

    public function testAFactPrivacyIsSetExplicitly(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $fact = $this->createTheme($user, 'Work', '- a')->getFacts()->first();

        $data = $this->api($client, 'PATCH', '/api/web/memory/facts/'.$fact->getId().'/privacy', ['privacy' => 'public']);
        self::assertResponseIsSuccessful();
        self::assertSame('public', $data['privacy']);

        $this->api($client, 'PATCH', '/api/web/memory/facts/'.$fact->getId().'/privacy', ['privacy' => 'public']);
        self::assertSame(PrivacyLevel::PUBLIC, $fact->getPrivacy());

        $this->api($client, 'PATCH', '/api/web/memory/facts/'.$fact->getId().'/privacy', ['privacy' => 'secret']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAFactIsAddedPrivateOrWithAnExplicitLevel(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $theme = $this->createTheme($user, 'Work', '- a');
        $url = '/api/web/memory/themes/'.$theme->getId().'/facts';

        $data = $this->api($client, 'POST', $url, ['content' => '  Uses Vim  ']);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('Uses Vim', $data['content']);
        self::assertSame('private', $data['privacy']);

        $data = $this->api($client, 'POST', $url, ['content' => 'Likes tea', 'privacy' => 'public']);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('public', $data['privacy']);
        self::assertSame(['a', 'Uses Vim', 'Likes tea'], array_column($this->api($client, 'GET', '/api/web/memory')['themes'][0]['facts'], 'content'));
    }

    public function testAFactNeedsNonBlankUniqueContent(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $theme = $this->createTheme($user, 'Work', '- Uses Vim');
        $url = '/api/web/memory/themes/'.$theme->getId().'/facts';

        $this->api($client, 'POST', $url, ['content' => '   ']);
        self::assertResponseStatusCodeSame(422);

        $data = $this->api($client, 'POST', $url, ['content' => 'uses  vim']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['content'], array_column($data['violations'], 'propertyPath'));

        $this->api($client, 'POST', $url, ['content' => 'x', 'privacy' => 'secret']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAFactThatRewordsAStoredOneIsRefusedButAContradictionIsNot(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $theme = $this->createTheme($user, 'Goûts', "- Aime le café\n- Possède une Golf de 2017");
        $url = '/api/web/memory/themes/'.$theme->getId().'/facts';

        $this->api($client, 'POST', $url, ['content' => 'Possède une Golf de 2017.']);
        self::assertResponseStatusCodeSame(422);

        $this->api($client, 'POST', $url, ['content' => "N'aime pas le café"]);
        self::assertResponseStatusCodeSame(201);
    }

    public function testAFactIsEditedKeepingItsLevelAndDeleted(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $theme = $this->createTheme($user, 'Work', "- a\n- b");
        [$a, $b] = $theme->getFacts()->toArray();
        $a->setPrivacy(PrivacyLevel::PUBLIC);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $a->setAbout('Something');
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $data = $this->api($client, 'PUT', '/api/web/memory/facts/'.$a->getId(), ['content' => 'a2']);
        self::assertResponseIsSuccessful();
        self::assertSame(['a2', 'public'], [$data['content'], $data['privacy']]);
        // reworded: the nightly pass asks its subject again
        self::getContainer()->get(EntityManagerInterface::class)->refresh($a);
        self::assertFalse($a->isAboutKnown());
        self::assertNull($a->getAbout());

        $this->api($client, 'PUT', '/api/web/memory/facts/'.$a->getId(), ['content' => 'B']);
        self::assertResponseStatusCodeSame(422);

        $this->api($client, 'PUT', '/api/web/memory/facts/'.$a->getId(), ['content' => 'a2']);
        self::assertResponseIsSuccessful();

        $this->api($client, 'DELETE', '/api/web/memory/facts/'.$b->getId());
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['a2'], array_column($this->api($client, 'GET', '/api/web/memory')['themes'][0]['facts'], 'content'));
    }

    public function testEveryEditOfTheFactsQueuesTheRewriteOfTheNoteAMinuteLater(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $theme = $this->createTheme($user, 'Work', "- Uses Vim\n- Uses Symfony");
        $base = '/api/web/memory';
        $facts = array_map(static fn (MemoryFact $f): int => (int) $f->getId(), $theme->getFacts()->toArray());

        $edits = [
            'add a fact' => ['POST', $base.'/themes/'.$theme->getId().'/facts', ['content' => 'Lives in Lyon']],
            'reword a fact' => ['PUT', $base.'/facts/'.$facts[0], ['content' => 'Uses Neovim']],
            'publish a fact' => ['PATCH', $base.'/facts/'.$facts[0].'/privacy', ['privacy' => 'public']],
            'set the theme private' => ['POST', $base.'/themes/'.$theme->getId().'/privacy', ['privacy' => 'private']],
            'delete a fact' => ['DELETE', $base.'/facts/'.$facts[1], null],
        ];

        foreach ($edits as $label => [$method, $uri, $body]) {
            $this->api($client, $method, $uri, $body);
            self::assertResponseIsSuccessful($label);

            // the kernel resets its in-memory transports at the start of each request
            $queued = self::getContainer()->get('messenger.transport.background');
            self::assertInstanceOf(InMemoryTransport::class, $queued);
            $refreshes = array_values(array_filter($queued->getSent(), static fn ($e): bool => $e->getMessage() instanceof RefreshMemoryTheme));
            self::assertCount(1, $refreshes, $label);
            self::assertSame($theme->getId(), $refreshes[0]->getMessage()->themeId, $label);
            self::assertSame(60_000, $refreshes[0]->last(DelayStamp::class)?->getDelay(), $label);
        }
    }

    public function testAThemeIsRenamedWithoutItsContent(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $theme = $this->createTheme($user, 'Work', '- a');
        $this->createTheme($user, 'Home', '- b');
        $url = '/api/web/memory/themes/'.$theme->getId();

        $data = $this->api($client, 'PATCH', $url, ['name' => ' Career ']);
        self::assertResponseIsSuccessful();
        self::assertSame('Career', $data['name']);
        self::assertSame(['a'], array_column($data['facts'], 'content'));

        $data = $this->api($client, 'PATCH', $url, ['name' => 'home']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['name'], array_column($data['violations'], 'propertyPath'));

        $this->api($client, 'PATCH', $url, ['name' => '  ']);
        self::assertResponseStatusCodeSame(422);

        $data = $this->api($client, 'PATCH', $url, []);
        self::assertResponseIsSuccessful();
        self::assertSame('Career', $data['name']);
    }

    public function testAWholeThemeIsSetPrivate(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $theme = $this->createTheme($user, 'Work', "- a\n- b");
        $theme->getFacts()->first()->setPrivacy(PrivacyLevel::PUBLIC);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $data = $this->api($client, 'POST', '/api/web/memory/themes/'.$theme->getId().'/privacy', ['privacy' => 'private']);

        self::assertResponseIsSuccessful();
        self::assertSame(['private', 'private'], array_column($data['facts'], 'privacy'));

        $this->api($client, 'POST', '/api/web/memory/themes/'.$theme->getId().'/privacy', ['privacy' => 'secret']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testTheInterviewStartsAnInterviewConversationOpenedInTheOwnersLanguage(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne()->setLocale('fr');
        $client->loginUser($user);

        $data = $this->api($client, 'POST', '/api/web/memory/interview');

        self::assertResponseStatusCodeSame(201);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $conversation = $em->getRepository(Conversation::class)->findOneBy(['owner' => $user]);
        self::assertSame($conversation->getUuid()->toRfc4122(), $data['uuid']);
        self::assertTrue($conversation->isInterview());
        self::assertFalse($conversation->isTemporary());
        $first = $em->getRepository(\App\Entity\ChatMessage::class)->findOneBy(['conversation' => $conversation]);
        self::assertStringContainsString('Faisons connaissance', (string) $first?->getContent());
    }

    public function testTheInterviewIsRefusedWhileMemoryGenerationIsOff(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne()->setMemoryGeneration(false));

        $data = $this->api($client, 'POST', '/api/web/memory/interview');

        self::assertResponseStatusCodeSame(409);
        self::assertSame('memory_generation_disabled', $data['code']);
    }

    public function testTheInterviewNeedsASessionAndTheFixedTopicsAreGone(): void
    {
        $client = self::createClient();
        $this->api($client, 'POST', '/api/web/memory/interview');
        self::assertResponseStatusCodeSame(401);

        $client->loginUser(UserFactory::createOne());
        $this->api($client, 'POST', '/api/web/memory/onboarding', ['topic' => 'work']);
        self::assertResponseStatusCodeSame(404);
        self::assertArrayNotHasKey('topics', $this->api($client, 'GET', '/api/web/memory'));
    }

    /**
     * @param array<string, string>|null $body
     */
    #[DataProvider('foreignAccessCases')]
    public function testAnotherUsersMemoryIsForbidden(string $method, string $path, ?array $body): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $theme = $this->createTheme(UserFactory::createOne(), 'Theirs', '- secret');

        $path = str_replace(['{theme}', '{fact}'], [(string) $theme->getId(), (string) $theme->getFacts()->first()->getId()], $path);
        $this->api($client, $method, $path, $body);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>|null}>
     */
    public static function foreignAccessCases(): iterable
    {
        yield 'delete' => ['DELETE', '/api/web/memory/themes/{theme}', null];
        yield 'privacy' => ['PATCH', '/api/web/memory/facts/{fact}/privacy', ['privacy' => 'public']];
        yield 'rename' => ['PATCH', '/api/web/memory/themes/{theme}', ['name' => 'x']];
        yield 'theme privacy' => ['POST', '/api/web/memory/themes/{theme}/privacy', ['privacy' => 'public']];
        yield 'add fact' => ['POST', '/api/web/memory/themes/{theme}/facts', ['content' => 'x']];
        yield 'edit fact' => ['PUT', '/api/web/memory/facts/{fact}', ['content' => 'x']];
        yield 'delete fact' => ['DELETE', '/api/web/memory/facts/{fact}', null];
    }

    public function testTheCatchAllThemeCanNeitherBeRenamedNorDeleted(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $theme = $this->createTheme($user, 'Other', '- a');
        $theme->setCatchAll(true);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $data = $this->api($client, 'PATCH', '/api/web/memory/themes/'.$theme->getId(), ['name' => 'Misc']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('catch_all_theme', $data['code']);

        $this->api($client, 'DELETE', '/api/web/memory/themes/'.$theme->getId());
        self::assertResponseStatusCodeSame(409);

        $this->api($client, 'POST', '/api/web/memory/themes/'.$theme->getId().'/facts', ['content' => 'b']);
        self::assertResponseStatusCodeSame(201);
    }

    public function testAThemeCarriesItsSummaryUpdateDateAndCatchAllFlag(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $theme = $this->createTheme($user, 'Work', '- a');
        $theme->writeSummaries('Works on a thing.', null)->factsChanged();
        $theme->writeSummaries('Works on a thing.', null);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $data = $this->api($client, 'GET', '/api/web/memory')['themes'][0];

        self::assertSame('Works on a thing.', $data['summary']);
        self::assertNotNull($data['updated_at']);
        self::assertFalse($data['catch_all']);
    }

    public function testChangingAFactsLevelDropsThePublicSummaryAtOnce(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $theme = $this->createTheme($user, 'Work', '- a');
        $fact = $theme->getFacts()->first();
        $fact->setPrivacy(PrivacyLevel::PUBLIC);
        $theme->writeSummaries('All.', 'Public only.');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->flush();

        $this->api($client, 'PATCH', '/api/web/memory/facts/'.$fact->getId().'/privacy', ['privacy' => 'private']);
        self::assertResponseIsSuccessful();

        $em->clear();
        $reloaded = $em->find(MemoryTheme::class, $theme->getId());
        self::assertInstanceOf(MemoryTheme::class, $reloaded);
        self::assertNull($reloaded->getPublicSummary());
        self::assertTrue($reloaded->isSummaryStale());
    }

    private function createTheme(User $owner, string $name, string $content): MemoryTheme
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $theme = (new MemoryTheme())->setOwner($owner)->setName($name);
        foreach (BulletList::split($content) as $line) {
            $theme->addFact((new MemoryFact())->setContent($line));
        }
        $em->persist($theme);
        $em->flush();

        return $theme;
    }
}
