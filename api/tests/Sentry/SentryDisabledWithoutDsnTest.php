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

namespace App\Tests\Sentry;

use Sentry\Client;
use Sentry\Event;
use Sentry\State\HubInterface;
use Sentry\Transport\ResultStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Sentry is opt-in: Ada ships with an empty SENTRY_DSN and must behave exactly as if the bundle
 * were not installed until someone fills it in. This pins that contract down — the kernel boots,
 * the SDK is wired, and capturing is a no-op rather than an error.
 *
 * Note Sentry\State\HubInterface is not Symfony\Component\Mercure\HubInterface, which
 * config/services.yaml swaps for a test double: same short name, unrelated services.
 */
final class SentryDisabledWithoutDsnTest extends KernelTestCase
{
    public function testHubIsWiredWithoutADsn(): void
    {
        self::bootKernel();

        $client = $this->hub()->getClient();

        self::assertNotNull($client, 'The SDK is always wired; only the DSN decides whether it sends.');
        self::assertNull($client->getOptions()->getDsn(), 'An absent or empty DSN normalizes to null.');
    }

    /**
     * The requirement itself: no DSN must mean no HTTP call, not a failing one. sentry-php has no
     * NullTransport — HttpTransport::send() short-circuits on a null DSN and reports SKIPPED.
     */
    public function testNothingLeavesTheProcessWithoutADsn(): void
    {
        self::bootKernel();

        $client = $this->hub()->getClient();
        self::assertInstanceOf(Client::class, $client);

        $result = $client->getTransport()->send(Event::createEvent());

        self::assertSame(ResultStatus::skipped(), $result->getStatus());
    }

    public function testCapturingWithoutADsnRaisesNothing(): void
    {
        self::bootKernel();

        $hub = $this->hub();

        // both entry points the app can reach: the Monolog handler captures events, the
        // ErrorListener captures exceptions.
        $hub->captureMessage('ada test message');
        $hub->captureException(new \RuntimeException('ada test exception'));

        self::assertNotNull($hub->getClient());
    }

    public function testTheReleaseFallsBackToTheImageVersion(): void
    {
        $previous = [$_SERVER['SENTRY_RELEASE'] ?? null, $_SERVER['ADA_VERSION'] ?? null];
        $_SERVER['SENTRY_RELEASE'] = '';
        $_SERVER['ADA_VERSION'] = '9.8.7';

        try {
            self::bootKernel();
            self::assertSame('9.8.7', $this->hub()->getClient()?->getOptions()->getRelease());
            self::ensureKernelShutdown();

            $_SERVER['SENTRY_RELEASE'] = 'custom';
            self::bootKernel();
            self::assertSame('custom', $this->hub()->getClient()->getOptions()->getRelease());
        } finally {
            self::ensureKernelShutdown();
            foreach (['SENTRY_RELEASE', 'ADA_VERSION'] as $i => $name) {
                if (null === $previous[$i]) {
                    unset($_SERVER[$name]);
                } else {
                    $_SERVER[$name] = $previous[$i];
                }
            }
        }
    }

    private function hub(): HubInterface
    {
        $hub = self::getContainer()->get(HubInterface::class);
        self::assertInstanceOf(HubInterface::class, $hub);

        return $hub;
    }
}
