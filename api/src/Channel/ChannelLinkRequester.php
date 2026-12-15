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

namespace App\Channel;

use App\Http\AppUrl;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Answers someone Ada does not know yet with the link that ties their account to an Ada account.
 * The link is a secret bound to them: it is only ever sent in private, and where they wrote from
 * is told nothing but that a private message is waiting.
 */
final readonly class ChannelLinkRequester
{
    public const string PATH = '/channels/link';

    public function __construct(
        private ChannelLinkTokens $tokens,
        private AppUrl $appUrl,
        private TranslatorInterface $translator,
        #[Autowire(service: 'limiter.channel_link')]
        private RateLimiterFactory $limiter,
        private LoggerInterface $logger,
    ) {
    }

    public function request(InboundEvent $event, ChannelAdapterInterface $adapter): void
    {
        // an account linked to nobody must not be able to flood its own direct messages, nor the token store
        if (!$this->limiter->create($event->channel.'|'.$event->user->id)->consume()->isAccepted()) {
            return;
        }

        $token = $this->tokens->issue($event->channel, $event->user, InboundKind::MESSAGE === $event->kind && null === $event->command && '' !== trim($event->text) ? $event : null);
        $url = $this->appUrl->absolute(self::PATH).'?token='.$token;

        try {
            $adapter->sendPrivately($event->user, $this->translator->trans('channel.link.prompt', ['url' => $url, 'minutes' => intdiv(ChannelLinkTokens::TTL_SECONDS, 60)]));
            if (!$event->direct) {
                $adapter->sendInThread($event->thread(), $this->translator->trans('channel.link.notice'));
            }
        } catch (ChannelRateLimited) {
            // the person writes again and gets a fresh link: nothing is worth queueing for someone unknown
            $this->logger->info('A messaging app refused the link prompt for now.', ['channel' => $event->channel]);
        }
    }
}
