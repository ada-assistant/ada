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

namespace App\Memory;

use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Repository\MemoryThemeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** the one place that makes the "Other" theme of an owner, in the owner's language */
final readonly class CatchAllThemeFactory
{
    public function __construct(
        private MemoryThemeRepository $themeRepository,
        private EntityManagerInterface $entityManager,
        private TranslatorInterface $translator,
    ) {
    }

    public function create(User $user): MemoryTheme
    {
        $name = $this->translator->trans('memory.catch_all_name', [], null, $user->getLocale());

        // a theme the user typed by that name must not make the unique constraint fail the night
        if (null !== $this->themeRepository->findOneByOwnerAndName($user, $name)) {
            $name .= ' (auto)';
        }

        $theme = (new MemoryTheme())->setOwner($user)->setName($name)->setCatchAll(true);
        $this->entityManager->persist($theme);

        return $theme;
    }
}
