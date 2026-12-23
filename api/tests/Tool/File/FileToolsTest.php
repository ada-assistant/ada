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

namespace App\Tests\Tool\File;

use App\Ai\ConversationContext;
use App\Ai\Streaming\TurnStepCollector;
use App\Artifact\StorageQuota;
use App\Entity\GeneratedMedia;
use App\Entity\User;
use App\Enum\MediaKind;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\File\GeneratedFileBuilder;
use App\File\OfficeFileBuilder;
use App\Media\GeneratedMediaRecorder;
use App\Media\GeneratedMediaStorage;
use App\Quota\TokenQuotaManager;
use App\Tool\File\CsvCreateTool;
use App\Tool\File\DocxCreateTool;
use App\Tool\File\FileCreateTool;
use App\Tool\File\PdfCreateTool;
use App\Tool\File\XlsxCreateTool;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class FileToolsTest extends KernelTestCase
{
    private string $dir;
    private TurnStepCollector $steps;
    private GeneratedMediaRecorder $recorder;
    private User $owner;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ada_tool_file_'.uniqid();
        $this->steps = new TurnStepCollector(new MockClock());
        $this->owner = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $this->owner]);
        $context = new ConversationContext();
        $context->set($conversation);
        $this->recorder = new GeneratedMediaRecorder($context, new GeneratedMediaStorage($this->dir, new Filesystem()), self::getContainer()->get(EntityManagerInterface::class), $this->steps, self::getContainer()->get(TokenQuotaManager::class), new NullLogger(), self::getContainer()->get(StorageQuota::class));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    private function stored(): GeneratedMedia
    {
        $media = self::getContainer()->get(EntityManagerInterface::class)->getRepository(GeneratedMedia::class)->findAll();
        self::assertCount(1, $media);

        return $media[0];
    }

    public function testATextFileIsStoredAndAttachedToTheOpenStep(): void
    {
        $this->steps->begin(1, 1, 's');
        $this->steps->open('file_create', null);

        $output = json_decode(new FileCreateTool(new GeneratedFileBuilder(), $this->recorder)->__invoke('hello.py', "print('hi')\n"), true, flags: \JSON_THROW_ON_ERROR);

        $media = $this->stored();
        self::assertSame(MediaKind::File, $media->getKind());
        self::assertSame('hello.py', $media->getFilename());
        self::assertSame('text/plain', $media->getMimeType());
        self::assertSame("print('hi')\n", file_get_contents(new GeneratedMediaStorage($this->dir, new Filesystem())->path($media)));
        self::assertSame([['id' => $media->getUuid()->toRfc4122(), 'kind' => 'file', 'filename' => 'hello.py', 'size' => 12]], $this->steps->steps()[0]['media']);
        self::assertSame('shown_to_user', $output['status']);
        self::assertStringNotContainsString($media->getUuid()->toRfc4122(), json_encode($output));
    }

    public function testAFileCostsNothingEvenOnceTheQuotaIsUsedUp(): void
    {
        $quota = self::getContainer()->get(TokenQuotaManager::class);
        $owner = $this->owner;
        $owner->setOutputTokenQuota(10);
        $quota->recordMedia($owner, ['input' => 0, 'output' => 10, 'raw_input' => 0, 'raw_output' => 0, 'model' => 'flux']);

        new FileCreateTool(new GeneratedFileBuilder(), $this->recorder)->__invoke('hello.py', "print('hi')\n");

        self::assertSame(10, $quota->getUsage($owner)->outputUsed);
        $this->stored();
    }

    public function testACsvIsStoredWithItsRows(): void
    {
        $output = json_decode(new CsvCreateTool(new GeneratedFileBuilder(), $this->recorder)->__invoke('villes', [['ville'], ['Paris']]), true, flags: \JSON_THROW_ON_ERROR);

        $media = $this->stored();
        self::assertSame('villes.csv', $media->getFilename());
        self::assertSame('text/csv', $media->getMimeType());
        self::assertSame(2, $output['rows']);
    }

    public function testAnOfficeDocumentIsStoredUnderItsOwnTypeAndExtension(): void
    {
        $builder = new OfficeFileBuilder(new GeneratedFileBuilder(), $this->dir.'/work');
        $storage = new GeneratedMediaStorage($this->dir, new Filesystem());
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $pdf = json_decode(new PdfCreateTool($builder, $this->recorder)->__invoke('note', "# Note\n\nHello"), true, flags: \JSON_THROW_ON_ERROR);
        new DocxCreateTool($builder, $this->recorder)->__invoke('note.docx', "# Note\n\nHello");
        $xlsx = json_decode(new XlsxCreateTool($builder, $this->recorder)->__invoke('table', [[['x']], [['y']]], ['A', 'B']), true, flags: \JSON_THROW_ON_ERROR);

        $stored = [];
        foreach ($em->getRepository(GeneratedMedia::class)->findAll() as $media) {
            $stored[$media->getFilename()] = [$media->getMimeType(), pathinfo($storage->path($media), \PATHINFO_EXTENSION)];
            self::assertFileExists($storage->path($media));
        }
        ksort($stored);
        self::assertSame([
            'note.docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'docx'],
            'note.pdf' => ['application/pdf', 'pdf'],
            'table.xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlsx'],
        ], $stored);
        self::assertSame('shown_to_user', $pdf['status']);
        self::assertSame(2, $xlsx['sheets']);
    }

    public function testNothingIsCreatedOnceTheStorageSpaceIsFull(): void
    {
        $context = new ConversationContext();
        $context->set(ConversationFactory::createOne(['owner' => $this->owner]));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $recorder = new GeneratedMediaRecorder($context, new GeneratedMediaStorage($this->dir, new Filesystem()), $em, $this->steps, self::getContainer()->get(TokenQuotaManager::class), new NullLogger(), new StorageQuota($em, 0));
        $em->persist(new GeneratedMedia($this->owner, $context->requireConversation(), MediaKind::Image, 'image/png', 1, 'p', 'm'));
        $em->flush();

        try {
            new FileCreateTool(new GeneratedFileBuilder(), $recorder)->__invoke('a.txt', 'x');
            self::fail('refused');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('storage space is full', $e->getMessage());
        }

        self::assertCount(1, $em->getRepository(GeneratedMedia::class)->findAll());
    }

    public function testARefusedFileLeavesNothingBehind(): void
    {
        try {
            new FileCreateTool(new GeneratedFileBuilder(), $this->recorder)->__invoke('run.exe', 'x');
            self::fail('refused');
        } catch (\InvalidArgumentException) {
        }

        self::assertCount(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(GeneratedMedia::class)->findAll());
    }

    public function testTheArgumentsAreRequired(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"content"');

        new FileCreateTool(new GeneratedFileBuilder(), $this->recorder)->__invoke('a.txt', '  ');
    }
}
