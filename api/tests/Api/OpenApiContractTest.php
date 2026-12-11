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

namespace App\Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * frontend/openapi.json is the contract the SPA's typed client is generated from, cli/openapi.json
 * documents what the `ada` CLI talks to: any change to an endpoint or resource must be committed
 * with its file.
 */
final class OpenApiContractTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function specs(): iterable
    {
        yield 'web' => ['default', 'frontend/openapi.json'];
        yield 'cli' => ['cli', 'cli/openapi.json'];
    }

    #[DataProvider('specs')]
    public function testTheCommittedSpecMatchesTheControllers(string $area, string $file): void
    {
        self::bootKernel();
        $tester = new CommandTester((new Application(self::$kernel))->find('nelmio:apidoc:dump'));
        $tester->execute(['--format' => 'json', '--area' => $area]);

        $committed = file_get_contents(self::getContainer()->getParameter('ada.root_dir').'/'.$file);

        self::assertSame(
            json_decode((string) $committed, true, flags: \JSON_THROW_ON_ERROR),
            json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR),
            $file.' is out of date: run `composer openapi:dump` and commit it.',
        );
    }
}
