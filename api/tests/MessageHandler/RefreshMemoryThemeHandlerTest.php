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

namespace App\Tests\MessageHandler;

use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Factory\UserFactory;
use App\Memory\MemoryLlm;
use App\Memory\MemoryMaintenanceGuard;
use App\Memory\ThemeSynthesizer;
use App\Mercure\UserEventPublisher;
use App\Message\RefreshMemoryTheme;
use App\MessageHandler\RefreshMemoryThemeHandler;
use App\Repository\MemoryThemeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class RefreshMemoryThemeHandlerTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private User $user;
    private ArrayAdapter $cache;
    private int $calls = 0;
    /** @var list<int> */
    private array $announced = [];

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->user = UserFactory::createOne();
        $this->cache = new ArrayAdapter();
    }

    private function handler(): RefreshMemoryThemeHandler
    {
        $llm = $this->createStub(MemoryLlm::class);
        $llm->method('writeTheme')->willReturnCallback(function (): array {
            ++$this->calls;

            return ['index' => 'Index.', 'synthesis' => 'Page.'];
        });
        $themes = self::getContainer()->get(MemoryThemeRepository::class);

        $events = $this->createStub(UserEventPublisher::class);
        $events->method('memoryThemeWritten')->willReturnCallback(function (User $owner, int $themeId): void {
            self::assertSame($this->user->getId(), $owner->getId());
            $this->announced[] = $themeId;
        });

        return new RefreshMemoryThemeHandler($themes, new ThemeSynthesizer($themes, $llm, $this->em), new MemoryMaintenanceGuard($this->cache), $events);
    }

    private function staleTheme(): MemoryTheme
    {
        $theme = (new MemoryTheme())->setOwner($this->em->getReference(User::class, $this->user->getId()))->setName('Voiture');
        $theme->addFact((new MemoryFact())->setContent('Possède une Golf'));
        $theme->addFact((new MemoryFact())->setContent('Possède une Seat'));
        $this->em->persist($theme);
        $this->em->flush();

        return $theme;
    }

    public function testAStaleThemeIsWrittenAndTheOwnerIsReleased(): void
    {
        $theme = $this->staleTheme();

        ($this->handler())(new RefreshMemoryTheme((int) $theme->getId()));

        self::assertSame(1, $this->calls);
        self::assertFalse($theme->isSynthesisStale());
        self::assertSame('Page.', $theme->getSynthesis());
        self::assertSame([$theme->getId()], $this->announced);
        self::assertTrue((new MemoryMaintenanceGuard($this->cache))->claim((int) $this->user->getId()));
    }

    public function testAThemeAnEarlierMessageAlreadyWroteIsLeftAlone(): void
    {
        $theme = $this->staleTheme();
        $handler = $this->handler();

        $handler(new RefreshMemoryTheme((int) $theme->getId()));
        $handler(new RefreshMemoryTheme((int) $theme->getId()));

        self::assertSame(1, $this->calls);
        self::assertCount(1, $this->announced);
    }

    public function testAnOwnerBeingProcessedElsewhereIsLeftToThatPass(): void
    {
        $theme = $this->staleTheme();
        (new MemoryMaintenanceGuard($this->cache))->claim((int) $this->user->getId());

        ($this->handler())(new RefreshMemoryTheme((int) $theme->getId()));

        self::assertSame(0, $this->calls);
        self::assertTrue($theme->isSynthesisStale());
        self::assertSame([], $this->announced);
    }

    public function testAThemeThatIsGoneIsIgnored(): void
    {
        ($this->handler())(new RefreshMemoryTheme(999_999));

        self::assertSame(0, $this->calls);
        self::assertSame([], $this->announced);
    }
}
