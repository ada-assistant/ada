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

namespace App\Health;

final readonly class HealthReport
{
    /**
     * @param list<HealthCheck> $checks
     */
    public function __construct(public array $checks)
    {
    }

    public function ok(): bool
    {
        foreach ($this->checks as $check) {
            if (!$check->ok) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int, array{name: string, ok: bool, detail: string}>
     */
    public function toArray(): array
    {
        return array_map(static fn (HealthCheck $c): array => ['name' => $c->name, 'ok' => $c->ok, 'detail' => $c->detail], $this->checks);
    }

    /**
     * @param array<int, array{name: string, ok: bool, detail: string}> $rows
     */
    public static function fromArray(array $rows): self
    {
        return new self(array_map(static fn (array $r): HealthCheck => new HealthCheck($r['name'], $r['ok'], $r['detail']), array_values($rows)));
    }
}
