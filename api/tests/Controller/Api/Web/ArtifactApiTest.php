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

use App\Artifact\ArtifactWriter;
use App\Entity\Artifact;
use App\Entity\User;
use App\Enum\ArtifactAuthor;
use App\Enum\ArtifactType;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\File\SlideDeck;
use App\Message\PurgeTemporaryConversations;
use App\MessageHandler\PurgeTemporaryConversationsHandler;
use App\Repository\ArtifactRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ArtifactApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private function artifact(User $owner, ArtifactType $type = ArtifactType::DOCUMENT, string $content = '# One'): Artifact
    {
        return self::getContainer()->get(ArtifactWriter::class)->create($owner, $type, 'Note', $content, ArtifactAuthor::ASSISTANT);
    }

    private static function url(Artifact $artifact, string $suffix = ''): string
    {
        return '/api/web/artifacts/'.$artifact->getUuid()->toRfc4122().$suffix;
    }

    public function testACodeArtifactDownloadsUnderItsFileName(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $writer = self::getContainer()->get(ArtifactWriter::class);

        // written before the first request: the reboot between two requests detaches the user
        $downloads = [];
        foreach (['backup.sh' => 'backup.sh', 'relevé.py' => 'relevé.py', 'The backup' => 'The backup.txt', 'run.exe' => 'run.exe.txt'] as $title => $filename) {
            $downloads[$filename] = self::url($writer->create($user, ArtifactType::CODE, $title, 'echo ok', ArtifactAuthor::ASSISTANT), '/source').'?download=1';
        }

        foreach ($downloads as $filename => $url) {
            $client->request('GET', $url);

            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Content-Type', 'text/plain; charset=utf-8');
            self::assertSame(HeaderUtils::makeDisposition('attachment', $filename, str_replace('é', 'e', $filename)), $client->getResponse()->headers->get('Content-Disposition'));
        }
    }

    public function testACodeArtifactHasNoFrame(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);

        $this->api($client, 'GET', self::url($this->artifact($user, ArtifactType::CODE, '<script>1</script>'), '/frame'));

        self::assertResponseStatusCodeSame(404);
    }

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();
        $artifact = $this->artifact(UserFactory::createOne(), ArtifactType::HTML, '<p>x</p>');

        foreach (['', '/versions', '/frame', '/source', '/export'] as $suffix) {
            $this->api($client, 'GET', self::url($artifact, $suffix));
            self::assertResponseStatusCodeSame(401);
        }
    }

    public function testSomeoneElsesArtifactIsRefusedOnEveryRoute(): void
    {
        $client = self::createClient();
        $artifact = $this->artifact(UserFactory::createOne(), ArtifactType::HTML, '<p>x</p>');
        $client->loginUser(UserFactory::createOne());

        foreach ([['GET', ''], ['GET', '/versions'], ['GET', '/frame'], ['GET', '/source'], ['GET', '/export'], ['PATCH', ''], ['POST', '/restore'], ['DELETE', '']] as [$method, $suffix]) {
            $this->api($client, $method, self::url($artifact, $suffix), 'GET' === $method ? null : ['version' => 1, 'title' => 'Mine']);
            self::assertResponseStatusCodeSame(403, $method.' '.$suffix);
        }
        self::assertSame('Note', self::getContainer()->get(ArtifactRepository::class)->find($artifact->getId())?->getTitle());
    }

    public function testTheOwnerReadsEditsAndRestoresTheirArtifact(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $artifact = $this->artifact($user);

        $shown = $this->api($client, 'GET', self::url($artifact));
        self::assertSame(['document', 'Note', 'private', 1, 1, 'assistant', '# One'], [$shown['type'], $shown['title'], $shown['privacy'], $shown['version'], $shown['current_version'], $shown['author'], $shown['content']]);

        $edited = $this->api($client, 'PATCH', self::url($artifact), ['title' => '  Renamed ', 'content' => '# Two', 'privacy' => 'public']);
        self::assertResponseIsSuccessful();
        self::assertSame(['Renamed', 'public', 2, 'user', '# Two'], [$edited['title'], $edited['privacy'], $edited['version'], $edited['author'], $edited['content']]);

        self::assertSame('# One', $this->api($client, 'GET', self::url($artifact).'?version=1')['content']);
        self::assertSame([[2, 'user'], [1, 'assistant']], array_map(static fn (array $v): array => [$v['number'], $v['author']], $this->api($client, 'GET', self::url($artifact, '/versions'))['versions']));

        $restored = $this->api($client, 'POST', self::url($artifact, '/restore'), ['version' => 1]);
        self::assertSame([3, '# One'], [$restored['version'], $restored['content']]);

        $this->api($client, 'GET', self::url($artifact).'?version=9');
        self::assertResponseStatusCodeSame(404);
    }

    public function testARefusedEditIsAProblemTheFormCanShow(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $artifact = $this->artifact($user);

        $problem = $this->api($client, 'PATCH', self::url($artifact), ['content' => '  ']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('artifact_empty', $problem['code']);

        $this->api($client, 'POST', self::url($artifact, '/restore'), ['version' => 4]);
        self::assertResponseStatusCodeSame(404);

        $this->api($client, 'PATCH', self::url($artifact), ['privacy' => 'everyone']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAnEditStartedFromAVersionThatIsNoLongerTheCurrentOneIsAConflict(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $artifact = $this->artifact($user);
        // the assistant wrote while the editor was open
        self::getContainer()->get(ArtifactWriter::class)->revise($artifact, '# Theirs', ArtifactAuthor::ASSISTANT);

        $problem = $this->api($client, 'PATCH', self::url($artifact), ['title' => 'Renamed', 'content' => '# Mine', 'base_version' => 1]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('artifact_conflict', $problem['code']);
        $kept = $this->api($client, 'GET', self::url($artifact));
        self::assertSame([2, '# Theirs', 'Note'], [$kept['current_version'], $kept['content'], $kept['title']]);

        // knowingly on top of it, or from the version that is the current one
        self::assertSame(3, $this->api($client, 'PATCH', self::url($artifact), ['content' => '# Mine'])['version']);
        self::assertSame(4, $this->api($client, 'PATCH', self::url($artifact), ['content' => '# Again', 'base_version' => 3])['version']);
    }

    public function testDeletingAnArtifactDeletesItsVersions(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $artifact = $this->artifact($user);

        $this->api($client, 'DELETE', self::url($artifact));

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, (int) self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM artifact_version'));
    }

    public function testTheFrameIsAnIsolatedPageThatReachesNoNetwork(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $artifact = $this->artifact($user, ArtifactType::HTML, '<script>document.title = 1</script>');

        $client->request('GET', self::url($artifact, '/frame'), server: ['HTTP_SEC_FETCH_DEST' => 'iframe', 'HTTP_HOST' => 'ada.test', 'HTTPS' => 'on']);

        self::assertResponseIsSuccessful();
        $response = $client->getResponse();
        self::assertSame('<script>document.title = 1</script>', $response->getContent());
        self::assertSame('text/html; charset=utf-8', $response->headers->get('Content-Type'));
        $csp = (string) $response->headers->get('Content-Security-Policy');
        // no allow-same-origin: the page gets an opaque origin, so neither the session cookie nor the API
        self::assertMatchesRegularExpression('/(^|; )sandbox allow-scripts(;|$)/', $csp);
        self::assertStringContainsString("default-src 'none'", $csp);
        self::assertStringContainsString("connect-src 'none'", $csp);
        self::assertStringContainsString("webrtc 'block'", $csp);
        self::assertStringContainsString("form-action 'none'", $csp);
        self::assertStringContainsString("script-src 'unsafe-inline' https://ada.test/artifact-lib/;", $csp);
        self::assertStringContainsString("frame-ancestors 'self'", $csp);
        self::assertStringNotContainsString('http:', $csp);
        self::assertStringNotContainsString('*', $csp);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function testTheFrameIsNeverAPageOfItsOwnNorADocumentArtifact(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);

        $client->request('GET', self::url($this->artifact($user, ArtifactType::HTML, '<p>x</p>'), '/frame'), server: ['HTTP_SEC_FETCH_DEST' => 'document']);
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', self::url($this->artifact($user), '/frame'), server: ['HTTP_SEC_FETCH_DEST' => 'iframe']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testADiagramSourceIsDataOfTheFrameNeverItsMarkup(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $artifact = $this->artifact($user, ArtifactType::DIAGRAM, "graph TD\nA --> B</pre><script>alert(1)</script>");

        $client->request('GET', self::url($artifact, '/frame').'?theme=dark', server: ['HTTP_SEC_FETCH_DEST' => 'iframe']);

        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('A --&gt; B&lt;/pre&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>alert(1)', $html);
        self::assertStringContainsString('src="/artifact-lib/mermaid.js"', $html);
        self::assertStringContainsString("securityLevel: 'strict'", $html);
        self::assertStringContainsString('"darkMode":true', $html);
        // the canvas around the frame is told a size and nothing else
        self::assertStringContainsString("parent.postMessage(Object.assign({ ada: 'diagram' }, size), '*')", $html);
    }

    public function testAnSvgIsServedAsAnInertImageAndAnySourceAsADownload(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $svg = $this->artifact($user, ArtifactType::SVG, '<svg viewBox="0 0 1 1"><script>alert(1)</script></svg>');

        $client->request('GET', self::url($svg, '/source'));
        $image = $client->getResponse();
        self::assertSame('image/svg+xml', $image->headers->get('Content-Type'));
        self::assertStringContainsString('sandbox', (string) $image->headers->get('Content-Security-Policy'));
        self::assertStringNotContainsString('script-src', (string) $image->headers->get('Content-Security-Policy'));
        self::assertStringStartsWith('inline', (string) $image->headers->get('Content-Disposition'));

        $client->request('GET', self::url($this->artifact($user, ArtifactType::HTML, '<p>x</p>'), '/source').'?download=1');
        $download = $client->getResponse();
        self::assertSame('text/plain; charset=utf-8', $download->headers->get('Content-Type'));
        self::assertSame('attachment; filename=note.html', $download->headers->get('Content-Disposition'));
        self::assertSame("default-src 'none'; sandbox", $download->headers->get('Content-Security-Policy'));
    }

    public function testADocumentAndADeckExportToFilesThatAreNeverStored(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $document = $this->artifact($user, ArtifactType::DOCUMENT, "# Report\n\nBody");
        $deck = $this->artifact($user, ArtifactType::SLIDES, "# Kickoff\n---\n## Goals\n\n- One");

        foreach ([[$document, 'pdf', '%PDF-', 'application/pdf'], [$document, 'docx', 'PK', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'], [$deck, 'pdf', '%PDF-', 'application/pdf'], [$deck, 'pptx', 'PK', 'application/vnd.openxmlformats-officedocument.presentationml.presentation']] as [$artifact, $format, $magic, $mime]) {
            $client->request('GET', self::url($artifact, '/export').'?format='.$format);

            self::assertResponseIsSuccessful($format);
            $response = $client->getResponse();
            self::assertStringStartsWith($magic, (string) $response->getContent());
            self::assertSame($mime, $response->headers->get('Content-Type'));
            self::assertSame('attachment; filename=note.'.$format, $response->headers->get('Content-Disposition'));
            self::assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
        }

        self::assertSame(0, (int) self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM generated_media'));
    }

    public function testAnArtifactOnlyExportsToTheFormatsOfItsType(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);

        // made before the first request: the kernel reboots between two of them
        $page = $this->artifact($user, ArtifactType::HTML, '<p>x</p>');
        $document = $this->artifact($user);
        $deck = $this->artifact($user, ArtifactType::SLIDES, '# x');

        foreach ([[$page, 'pdf'], [$document, 'pptx'], [$deck, 'docx'], [$document, 'exe']] as [$artifact, $format]) {
            $client->request('GET', self::url($artifact, '/export').'?format='.$format);
            self::assertResponseStatusCodeSame(404, $artifact->getType()->value.' as '.$format);
        }
    }

    public function testADeckTooLongToRenderIsRefusedAndSoIsAnExportTooMany(): void
    {
        $client = self::createClient();
        self::getContainer()->get('cache.rate_limiter')->clear();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $deck = $this->artifact($user, ArtifactType::SLIDES, implode("\n---\n", array_fill(0, SlideDeck::MAX_SLIDES + 1, '## Slide')));
        $short = $this->artifact($user, ArtifactType::SLIDES, "# Wide\n---\n## Table\n\n|".str_repeat('x|', 5000)."\n".str_repeat("- line\n", 500));

        foreach (['pdf', 'pptx'] as $format) {
            $problem = $this->api($client, 'GET', self::url($deck, '/export').'?format='.$format);
            self::assertResponseStatusCodeSame(422, $format);
            self::assertSame('artifact_export_failed', $problem['code']);
        }

        // a table or a slide past what a slide holds is cut, not rendered whole
        $client->request('GET', self::url($short, '/export').'?format=pptx');
        self::assertResponseIsSuccessful();
        self::assertLessThan(200_000, \strlen((string) $client->getResponse()->getContent()));

        // config/packages/rate_limiter.yaml: artifact_export = 20 / minute per user
        self::getContainer()->get('limiter.artifact_export')->create((string) $user->getId())->consume(17);
        $this->api($client, 'GET', self::url($short, '/export').'?format=pptx');
        self::assertResponseStatusCodeSame(429);
        self::getContainer()->get('cache.rate_limiter')->clear();
    }

    public function testATemporaryConversationTakesItsArtifactsWithItAndAnOrdinaryOneLeavesThem(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $writer = self::getContainer()->get(ArtifactWriter::class);
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $ordinary = ConversationFactory::createOne(['owner' => $user]);
        $deleted = ConversationFactory::createOne(['owner' => $user, 'temporary' => true]);
        $expired = ConversationFactory::createOne(['owner' => $user, 'temporary' => true]);
        $em->getConnection()->executeStatement('UPDATE conversation SET last_activity_at = :at, updated_at = :at, created_at = :at WHERE id = :id', ['at' => '2020-01-01 00:00:00', 'id' => $expired->getId()]);
        foreach ([$ordinary, $deleted, $expired] as $conversation) {
            $writer->create($user, ArtifactType::DOCUMENT, 'In '.$conversation->getId(), '# x', ArtifactAuthor::ASSISTANT, conversation: $conversation);
        }
        $kept = 'In '.$ordinary->getId();

        $this->api($client, 'DELETE', '/api/web/conversations/'.$ordinary->getUuid()->toRfc4122());
        $this->api($client, 'DELETE', '/api/web/conversations/'.$deleted->getUuid()->toRfc4122());
        self::getContainer()->get(PurgeTemporaryConversationsHandler::class)(new PurgeTemporaryConversations());

        $em->clear();
        $left = self::getContainer()->get(ArtifactRepository::class)->findAll();
        self::assertSame([$kept], array_map(static fn (Artifact $a): string => $a->getTitle(), $left));
        self::assertSame(1, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM artifact_version'));
    }
}
