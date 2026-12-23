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

use App\Security\SecretCipher;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What can be told about the installation without calling anyone: the settings that are silently
 * missing until the day they are needed. A finding never quotes a value, only whether it is set.
 */
final readonly class Diagnostics
{
    public const string OK = 'ok';
    public const string INFO = 'info';
    public const string WARNING = 'warning';
    public const string ERROR = 'error';

    public function __construct(
        private InstanceConfigStore $store,
        private ConfigReport $report,
        private SecretCipher $cipher,
        private TranslatorInterface $translator,
        #[Autowire('%env(default::MAILER_DSN)%')]
        private ?string $mailerDsn = null,
        #[Autowire('%env(default::VAPID_PUBLIC_KEY)%')]
        private ?string $vapidPublicKey = null,
        #[Autowire('%env(default::VAPID_PRIVATE_KEY)%')]
        private ?string $vapidPrivateKey = null,
        #[Autowire('%env(default::SENTRY_DSN)%')]
        private ?string $sentryDsn = null,
        #[Autowire('%ada.version%')]
        private ?string $version = null,
    ) {
    }

    /** @return list<array{id: string, level: string, label: string}> */
    public function findings(): array
    {
        $report = $this->report->build();
        $findings = [];

        if (null !== $report['error']) {
            $findings[] = $this->finding('configuration', self::ERROR, $report['error']);
        }
        foreach ($report['warnings'] as $warning) {
            $findings[] = $this->finding('configuration', self::WARNING, $warning);
        }

        $findings[] = str_starts_with((string) $this->mailerDsn, 'null://') || '' === (string) $this->mailerDsn
            ? $this->finding('mailer', self::WARNING, $this->translator->trans('admin.diagnostics.mailer.missing'))
            : $this->finding('mailer', self::OK, $this->translator->trans('admin.diagnostics.mailer.set'));

        $findings[] = '' === (string) $this->vapidPublicKey || '' === (string) $this->vapidPrivateKey
            ? $this->finding('push', self::WARNING, $this->translator->trans('admin.diagnostics.push.missing'))
            : $this->finding('push', self::OK, $this->translator->trans('admin.diagnostics.push.set'));

        $findings[] = $this->cipher->usesAppSecretFallback()
            ? $this->finding('encryption_key', self::WARNING, $this->translator->trans('admin.diagnostics.encryption_key.fallback'))
            : $this->finding('encryption_key', self::OK, $this->translator->trans('admin.diagnostics.encryption_key.set'));

        $version = (string) $this->version ?: 'dev';
        $findings[] = \in_array($version, ['dev', 'latest'], true)
            ? $this->finding('version', self::INFO, $this->translator->trans('admin.diagnostics.version.unpinned', ['version' => $version]))
            : $this->finding('version', self::OK, $this->translator->trans('admin.diagnostics.version.pinned', ['version' => $version]));

        $findings[] = $this->hasWebSearch()
            ? $this->finding('web_search', self::OK, $this->translator->trans('admin.diagnostics.web_search.set'))
            : $this->finding('web_search', self::INFO, $this->translator->trans('admin.diagnostics.web_search.missing'));

        $findings[] = '' === (string) $this->sentryDsn
            ? $this->finding('sentry', self::INFO, $this->translator->trans('admin.diagnostics.sentry.missing'))
            : $this->finding('sentry', self::OK, $this->translator->trans('admin.diagnostics.sentry.set'));

        return $findings;
    }

    private function hasWebSearch(): bool
    {
        try {
            return '' !== $this->store->current()->webSearchApiKey();
        } catch (\RuntimeException) {
            return false;
        }
    }

    /** @return array{id: string, level: string, label: string} */
    private function finding(string $id, string $level, string $label): array
    {
        return ['id' => $id, 'level' => $level, 'label' => $label];
    }
}
