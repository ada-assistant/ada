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

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What an approval button carries back: `a:<id>:<y|n>:<mac>`. It fits the smallest platform limit
 * (64 bytes) and is the only proof on a platform that signs nothing: a forged or edited value
 * names no approval.
 */
final readonly class ApprovalButtonToken
{
    private const int MAC_LENGTH = 16;

    public function __construct(
        #[Autowire('%kernel.secret%')]
        #[\SensitiveParameter]
        private string $secret,
    ) {
    }

    public function issue(int $approvalId, bool $allow): string
    {
        $payload = \sprintf('a:%d:%s', $approvalId, $allow ? 'y' : 'n');

        return $payload.':'.$this->mac($payload);
    }

    /**
     * @return array{approvalId: int, allow: bool}|null
     */
    public function read(string $data): ?array
    {
        if (1 !== preg_match('/^(a:(\d{1,18}):([yn])):([a-f0-9]{'.self::MAC_LENGTH.'})$/D', $data, $m)) {
            return null;
        }

        return hash_equals($this->mac($m[1]), $m[4]) ? ['approvalId' => (int) $m[2], 'allow' => 'y' === $m[3]] : null;
    }

    private function mac(string $payload): string
    {
        return substr(hash_hmac('sha256', 'channel-approval|'.$payload, $this->secret), 0, self::MAC_LENGTH);
    }
}
