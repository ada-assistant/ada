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

namespace App\Config;

use App\Ai\Platform\ConfiguredPlatforms;
use App\Ai\Tier\MemoryLlmFactory;
use App\Entity\User;
use App\Notification\NotificationDispatcher;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The tries an administrator asks for: they really send, so that a wrong setting shows now and to
 * them. The outcome is a yes or no and the class of the error, whose message could quote a DSN, a key
 * or what a provider answered.
 */
class DiagnosticProbe
{
    public function __construct(
        private readonly InstanceConfigStore $store,
        private readonly ConfiguredPlatforms $platforms,
        private readonly NotificationDispatcher $notifications,
        // the transport itself and not the mailer, which would hand the message to the queue
        #[Autowire(service: 'mailer.transports')]
        private readonly TransportInterface $transport,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return array{ok: bool, error_class: string|null, duration_ms: int} */
    public function mail(User $admin): array
    {
        $locale = $admin->getLocale();

        return $this->timed('mail', function () use ($admin, $locale): bool {
            $this->transport->send((new Email())
                ->to((string) $admin->getEmail())
                ->subject($this->translator->trans('admin.diagnostics.test_subject', locale: $locale))
                ->text($this->translator->trans('admin.diagnostics.test_body', locale: $locale)));

            return true;
        });
    }

    /** @return array{ok: bool, error_class: string|null, duration_ms: int} */
    public function push(User $admin): array
    {
        $locale = $admin->getLocale();

        return $this->timed('push', fn (): bool => $this->notifications->pushTest( // @igor-ignore sends a notification, the service keeps nothing
            $admin,
            $this->translator->trans('admin.diagnostics.test_subject', locale: $locale),
            $this->translator->trans('admin.diagnostics.test_body', locale: $locale),
        ));
    }

    /**
     * One word from a text model, through the same options a turn would use. Not metered.
     *
     * @return array{ok: bool, error_class: string|null, duration_ms: int}|null null for a name that is no text model
     */
    public function model(string $name): ?array
    {
        $model = $this->textModels()[$name] ?? null;
        if (null === $model) {
            return null;
        }

        return $this->timed('model', function () use ($model): bool {
            $options = array_merge($model['options'], MemoryLlmFactory::internalReasoningOptions($model['reasoning'] ?? null), ['max_tokens' => 64]);
            $this->platforms->get($model['platform'])->invoke($model['model'], new MessageBag(Message::ofUser('Answer with the single word: ok')), $options)->asText();

            return true;
        });
    }

    /** @return array<string, array<string, mixed>> */
    public function textModels(): array
    {
        try {
            return array_filter($this->store->current()->models(), static fn (array $model): bool => AdaConfig::OUTPUT_TEXT === $model['output']);
        } catch (\RuntimeException) {
            return [];
        }
    }

    /**
     * @param \Closure(): bool $try
     *
     * @return array{ok: bool, error_class: string|null, duration_ms: int}
     */
    private function timed(string $what, \Closure $try): array
    {
        $started = hrtime(true);
        $error = null;
        try {
            $ok = $try();
        } catch (\Throwable $e) {
            $ok = false;
            $error = (new \ReflectionClass($e))->getShortName();
            // the class only, like the answer: a transport error quotes addresses
            $this->logger->info('A diagnostic try failed.', ['try' => $what, 'error_class' => $e::class]);
        }

        return ['ok' => $ok, 'error_class' => $error, 'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000)];
    }
}
