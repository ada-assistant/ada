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

namespace App\Tests\DependencyInjection;

use App\Media\AudioGenerator;
use App\Media\ImageGenerator;
use App\Media\VideoGenerator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * AdaMediaModelPass hands each generator %env()% placeholders for the platform of its configured
 * "output" model: an unresolved one would only blow up when the service is built.
 */
final class MediaModelKernelSmokeTest extends KernelTestCase
{
    public function testEachGeneratorIsWiredFromItsConfiguredModel(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $image = $container->get(ImageGenerator::class);
        $audio = $container->get(AudioGenerator::class);
        $video = $container->get(VideoGenerator::class);

        self::assertInstanceOf(ImageGenerator::class, $image);
        self::assertInstanceOf(AudioGenerator::class, $audio);
        self::assertInstanceOf(VideoGenerator::class, $video);
        self::assertTrue($image->isConfigured());
        self::assertTrue($audio->isConfigured());
        self::assertTrue($video->isConfigured());
        self::assertSame('flux-test', $image->model());
        self::assertSame('tts-test', $audio->model());
        self::assertSame('veo-test', $video->model());
    }
}
