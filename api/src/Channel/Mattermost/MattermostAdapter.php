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

namespace App\Channel\Mattermost;

use App\Channel\ApprovalView;
use App\Channel\ChannelAdapterInterface;
use App\Channel\ChannelAttachmentSourceInterface;
use App\Channel\ChannelCapabilities;
use App\Channel\ExternalPost;
use App\Channel\ExternalUser;
use App\Channel\InboundAttachment;
use App\Channel\RenderedReply;
use App\Channel\ThreadRef;
use App\Http\AppUrl;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

final readonly class MattermostAdapter implements ChannelAdapterInterface, ChannelAttachmentSourceInterface
{
    // a typing indicator fades after about five seconds
    private const int TYPING_TTL_SECONDS = 4;
    private const string PLACEHOLDER = '_…_';

    // what the server says about itself is asked once an hour, not once a message
    private const int SERVER_FACTS_TTL_SECONDS = 3600;

    public function __construct(
        private MattermostClient $client,
        private AppUrl $appUrl,
        #[Autowire(service: 'cache.app')]
        private CacheInterface $cache,
    ) {
    }

    public function name(): string
    {
        return MattermostClient::NAME;
    }

    public function capabilities(): ChannelCapabilities
    {
        return new ChannelCapabilities(
            maxLength: (int) $this->serverFact('max_post_size', fn (): int => $this->client->maxPostSize()),
            // a button posts its context back as JSON: nothing like the 64 bytes of other platforms
            maxButtonData: 2000,
            workingIndicatorTtl: self::TYPING_TTL_SECONDS,
            canFetchHistory: true,
        );
    }

    public function startReply(ThreadRef $thread): string
    {
        $where = MattermostThread::of($thread);

        return $this->client->createPost($where->channelId, self::PLACEHOLDER, $where->rootId);
    }

    public function updateReply(ThreadRef $thread, string $handle, string $text): void
    {
        $this->client->patchPost($handle, self::quiet($text));
    }

    public function finishReply(ThreadRef $thread, ?string $handle, RenderedReply $reply): void
    {
        $where = MattermostThread::of($thread);

        foreach ($reply->chunks as $i => $chunk) {
            if (0 === $i && null !== $handle) {
                $this->client->patchPost($handle, self::quiet($chunk));
            } else {
                $this->client->createPost($where->channelId, self::quiet($chunk), $where->rootId);
            }
        }
    }

    public function indicateWorking(ThreadRef $thread): void
    {
        $where = MattermostThread::of($thread);
        $this->client->typing($this->botUserId(), $where->channelId, $where->rootId);
    }

    public function sendPrivately(ExternalUser $user, string $text): void
    {
        $this->client->createPost($this->client->directChannel($this->botUserId(), $user->id), $text);
    }

    public function sendInThread(ThreadRef $thread, string $text): void
    {
        $where = MattermostThread::of($thread);
        $this->client->createPost($where->channelId, $text, $where->rootId);
    }

    public function askApproval(ThreadRef $thread, ApprovalView $approval): string
    {
        $where = MattermostThread::of($thread);
        $url = $this->appUrl->absolute('/webhooks/channels/'.MattermostClient::NAME);
        // an action id takes letters and digits only
        $button = static fn (string $id, string $label, string $data, string $style): array => [
            'id' => $id,
            'name' => $label,
            'type' => 'button',
            'style' => $style,
            'integration' => ['url' => $url, 'context' => ['data' => $data]],
        ];

        return $this->client->createPost($where->channelId, '', $where->rootId, ['attachments' => [[
            'title' => $approval->question,
            'text' => self::quiet($approval->summary),
            'actions' => [
                $button('allow', $approval->allowLabel, $approval->allowData, 'primary'),
                $button('deny', $approval->denyLabel, $approval->denyData, 'default'),
            ],
        ]]]);
    }

    public function resolveApproval(ThreadRef $thread, string $messageRef, ApprovalView $approval): void
    {
        $this->client->patchPost($messageRef, '', ['attachments' => [[
            'title' => $approval->question,
            'text' => trim(self::quiet($approval->summary)."\n\n**".$approval->outcome.'**'),
        ]]]);
    }

    public function downloadAttachment(InboundAttachment $attachment, int $maxBytes): string
    {
        return $this->client->downloadFile($attachment->ref, $maxBytes);
    }

    public function fetchContext(ThreadRef $thread, ?string $sinceRef): array
    {
        $written = array_values(array_filter(
            $this->client->thread(MattermostThread::of($thread)->rootId),
            fn (array $post): bool => '' === $post['type'] && $post['user_id'] !== $this->botUserId(),
        ));
        // a cursor that is gone (its post was deleted) reads the whole thread again rather than nothing
        $cut = null === $sinceRef ? false : array_search($sinceRef, array_column($written, 'id'), true);
        $new = array_values(array_filter(false === $cut ? $written : \array_slice($written, $cut + 1), static fn (array $post): bool => '' !== trim($post['message'])));

        $names = $this->client->displayNames(array_values(array_unique(array_column($new, 'user_id'))));

        return array_map(static fn (array $post): ExternalPost => new ExternalPost($post['id'], new ExternalUser($post['user_id'], $names[$post['user_id']] ?? ''), $post['message']), $new);
    }

    private function botUserId(): string
    {
        return (string) $this->serverFact('bot_user_id', fn (): string => $this->client->botUserId());
    }

    /**
     * @param \Closure(): (int|string) $ask
     */
    private function serverFact(string $name, \Closure $ask): int|string
    {
        // keyed by the server and the bot: another base_url or token is another answer
        $key = 'channel.mattermost.'.$name.'.'.hash('xxh128', $this->client->websocketUrl().'|'.$this->client->token());

        return $this->cache->get($key, static function (ItemInterface $item) use ($ask): int|string {
            $item->expiresAfter(self::SERVER_FACTS_TTL_SECONDS);

            return $ask();
        });
    }

    /**
     * The text comes from a model, which other people may have fed: it must not be able to notify
     * a whole channel. A zero-width space after the "@" keeps the word and drops the mention.
     */
    private static function quiet(string $text): string
    {
        return (string) preg_replace('/@(channel|all|here)\b/iu', "@\u{200B}$1", $text);
    }
}
