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

namespace App\Tests\Command;

use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Factory\UserFactory;
use App\Repository\MemoryFactRepository;
use App\Repository\MemoryThemeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class MemoryAuditCommandTest extends KernelTestCase
{
    private function tester(): CommandTester
    {
        self::bootKernel();

        return new CommandTester((new Application(self::$kernel))->find('ada:memory:audit'));
    }

    public function testItNeedsAKnownOwner(): void
    {
        $tester = $this->tester();

        self::assertSame(1, $tester->execute([]));
        self::assertSame(1, $tester->execute(['--owner' => 'nobody@example.com']));
    }

    public function testItCountsTheDuplicatesWithoutPrintingOrChangingAnything(): void
    {
        $user = UserFactory::createOne();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $car = (new MemoryTheme())->setOwner($user)->setName('Voiture');
        $car->addFact((new MemoryFact())->setContent('Possède une Golf de 2017'));
        $car->addFact((new MemoryFact())->setContent('Possède une Golf de 2017.'));
        $car->addFact((new MemoryFact())->setContent('Possède une Golf de 2017 qui a 120 000 km'));
        $gear = (new MemoryTheme())->setOwner($user)->setName('Équipement');
        $gear->addFact((new MemoryFact())->setContent('A une Volkswagen Golf 2017'));
        $em->persist($car);
        $em->persist($gear);
        $em->flush();

        $tester = $this->tester();
        $status = $tester->execute(['--owner' => $user->getEmail()]);
        $output = $tester->getDisplay();

        self::assertSame(0, $status);
        self::assertMatchesRegularExpression('/Voiture\s+3\s+1\s+2\s+0/', $output);
        self::assertStringNotContainsString('Golf', $output);
        self::assertSame(4, self::getContainer()->get(MemoryFactRepository::class)->count([]));
        self::assertCount(2, self::getContainer()->get(MemoryThemeRepository::class)->findByOwner($user));
    }
}
