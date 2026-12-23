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

namespace App\Tests\Config;

use App\Ai\Platform\ConfiguredPlatforms;
use App\Config\DiagnosticProbe;
use App\Entity\User;
use App\Notification\NotificationDispatcher;
use App\Tests\Double\StaticConfigStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class DiagnosticProbeTest extends TestCase
{
    public function testAFailureIsNamedByItsClassAndNeverByItsMessage(): void
    {
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('send')->willThrowException(new TransportException('could not reach smtp://user:SECRET@host'));

        $outcome = $this->probe($transport, $this->createStub(PlatformInterface::class))->mail((new User())->setEmail('a@b.test'));

        self::assertFalse($outcome['ok']);
        self::assertSame('TransportException', $outcome['error_class']);
        self::assertStringNotContainsString('SECRET', (string) json_encode($outcome));
    }

    public function testAModelThatCannotBeReachedIsReportedAsSuch(): void
    {
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willThrowException(new RuntimeException('401 bad key SECRET'));

        $outcome = $this->probe($this->createStub(TransportInterface::class), $platform)->model('small');

        self::assertNotNull($outcome);
        self::assertFalse($outcome['ok']);
        self::assertSame('RuntimeException', $outcome['error_class']);
    }

    private function probe(TransportInterface $transport, PlatformInterface $platform): DiagnosticProbe
    {
        $store = new StaticConfigStore([
            'platforms' => ['p' => ['base_url' => 'https://ai.test', 'api_key' => 'SECRET']],
            'models' => ['small' => ['platform' => 'p', 'model' => 'small-model']],
        ]);
        $platforms = $this->createStub(ConfiguredPlatforms::class);
        $platforms->method('get')->willReturn($platform);
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturn('text');

        return new DiagnosticProbe($store, $platforms, $this->createStub(NotificationDispatcher::class), $transport, $translator, new NullLogger());
    }
}
