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

namespace App\Logging;

use Sentry\Event;
use Sentry\EventHint;

/**
 * Sentry's `before_send`: takes the token out of a webhook URL before the event leaves.
 */
final readonly class SentryWebhookScrubber
{
    public function __invoke(Event $event, ?EventHint $hint = null): Event
    {
        $request = $event->getRequest();
        if (\is_string($request['url'] ?? null)) {
            $request['url'] = WebhookUrlProcessor::redact($request['url']);
            $event->setRequest($request);
        }

        if (null !== $event->getTransaction()) {
            $event->setTransaction(WebhookUrlProcessor::redact($event->getTransaction()));
        }

        return $event;
    }
}
