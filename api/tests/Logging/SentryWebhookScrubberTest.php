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

namespace App\Tests\Logging;

use App\Logging\SentryWebhookScrubber;
use PHPUnit\Framework\TestCase;
use Sentry\Event;

final class SentryWebhookScrubberTest extends TestCase
{
    public function testTheTokenLeavesTheEventsUrl(): void
    {
        $event = Event::createEvent();
        $event->setRequest(['url' => 'https://ada.test/webhooks/tasks/S3cretTokenS3cretToken', 'method' => 'POST']);
        $event->setTransaction('POST /webhooks/tasks/S3cretTokenS3cretToken');

        $scrubbed = (new SentryWebhookScrubber())($event);

        self::assertSame(['url' => 'https://ada.test/webhooks/tasks/<redacted>', 'method' => 'POST'], $scrubbed->getRequest());
        self::assertSame('POST /webhooks/tasks/<redacted>', $scrubbed->getTransaction());
    }

    public function testAnotherEventIsUntouched(): void
    {
        $event = Event::createEvent();
        $event->setRequest(['url' => 'https://ada.test/api/web/me']);

        self::assertSame(['url' => 'https://ada.test/api/web/me'], (new SentryWebhookScrubber())($event)->getRequest());
    }
}
