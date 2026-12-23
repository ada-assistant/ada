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

use App\Enum\PrivacyLevel;

/**
 * One entry of the "channels" section of the configuration. It holds tokens: built at runtime by
 * ChannelSettingsProvider, never a container parameter.
 */
final readonly class ChannelSettings
{
    /**
     * @param array<string, mixed> $options the platform's own keys
     */
    public function __construct(
        public string $name,
        public PrivacyLevel $privacy,
        #[\SensitiveParameter]
        private array $options = [],
    ) {
    }

    public function string(string $key, string $default = ''): string
    {
        $value = $this->options[$key] ?? $default;

        return \is_string($value) ? trim($value) : throw $this->invalid($key, 'a string');
    }

    // a setting the platform cannot work without
    public function required(string $key): string
    {
        $value = $this->string($key);

        return '' !== $value ? $value : throw new \RuntimeException(\sprintf('Ada config: "channels.%s.%s" is required.', $this->name, $key));
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->options[$key] ?? $default;

        return \is_int($value) ? $value : throw $this->invalid($key, 'an integer');
    }

    /**
     * @return list<string>
     */
    public function strings(string $key): array
    {
        $value = $this->options[$key] ?? [];
        if (!\is_array($value) || !array_is_list($value) || !array_all($value, static fn (mixed $item): bool => \is_string($item))) {
            throw $this->invalid($key, 'a list of strings');
        }

        return $value;
    }

    private function invalid(string $key, string $expected): \RuntimeException
    {
        return new \RuntimeException(\sprintf('Ada config: "channels.%s.%s" must be %s.', $this->name, $key, $expected));
    }
}
