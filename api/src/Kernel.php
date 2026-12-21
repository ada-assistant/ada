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

namespace App;

use App\DependencyInjection\AdaExtension;
use App\DependencyInjection\Compiler\ToolMetadataPass;
use App\Doctrine\Type\EncryptedStringType;
use App\Security\SecretCipher;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function boot(): void
    {
        parent::boot();

        // Doctrine instantiates DBAL types outside the container; inject the cipher once, post-boot
        EncryptedStringType::setCipher($this->container->get(SecretCipher::class));
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->registerExtension(new AdaExtension());

        $container->addCompilerPass(new ToolMetadataPass());
    }

    // the repository root: skills/ and translations/ live next to api/, not inside it
    public function getRootDir(): string
    {
        return \dirname($this->getProjectDir());
    }

    /**
     * @return array<string, mixed>
     */
    protected function getKernelParameters(): array
    {
        return parent::getKernelParameters() + ['ada.root_dir' => $this->getRootDir()];
    }
}
