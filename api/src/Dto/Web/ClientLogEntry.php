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

namespace App\Dto\Web;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * One line the SPA reports about itself. Everything is bounded: the client is the user's browser,
 * so nothing here is trusted beyond being short.
 */
final readonly class ClientLogEntry
{
    /**
     * @param array<string, string> $context     flat string facts (status, path, code…)
     * @param list<string>          $breadcrumbs the last things the SPA did, oldest first
     */
    public function __construct(
        #[Assert\Choice(choices: ['warning', 'error'])]
        public string $level,
        #[Assert\NotBlank]
        #[Assert\Length(max: 300)]
        public string $message,
        #[Assert\Length(max: 4000)]
        public ?string $stack = null,
        #[Assert\Length(max: 100)]
        public ?string $route = null,
        #[Assert\Length(max: 200)]
        public ?string $path = null,
        #[Assert\Length(max: 64)]
        public ?string $release = null,
        #[Assert\Count(max: 10)]
        #[Assert\All(constraints: [new Assert\Type('string'), new Assert\Length(max: 200)])]
        public array $context = [],
        #[Assert\Count(max: 20)]
        #[Assert\All(constraints: [new Assert\Type('string'), new Assert\Length(max: 200)])]
        public array $breadcrumbs = [],
    ) {
    }
}
