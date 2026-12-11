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

use App\Config\AdaConfig;
use App\DependencyInjection\AdaExtension;
use App\DependencyInjection\Compiler\AdaMediaModelPass;
use App\DependencyInjection\Compiler\AdaUtilityModelPass;
use App\DependencyInjection\Compiler\ExplainingToolboxPass;
use App\DependencyInjection\Compiler\McpToolboxPass;
use App\DependencyInjection\Compiler\PlatformRoundPass;
use App\DependencyInjection\Compiler\ToolMetadataPass;
use App\Doctrine\Type\EncryptedStringType;
use App\Security\SecretCipher;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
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

        // must run before the TYPE_OPTIMIZE alias/decorator passes (see AdaUtilityModelPass)
        $container->addCompilerPass(new AdaUtilityModelPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new AdaMediaModelPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);

        $container->addCompilerPass(new ToolMetadataPass());
        $container->addCompilerPass(new ExplainingToolboxPass());
        // decoration order is resolved by priority (see McpToolboxPass), not by registration order
        $container->addCompilerPass(new McpToolboxPass());
        // decorates 'ai.platform.*', a separate id namespace from 'ai.toolbox.*' above — no
        // ordering dependency on either pass (see PlatformRoundPass's own docblock)
        $container->addCompilerPass(new PlatformRoundPass());
    }

    private function configureContainer(ContainerConfigurator $container, LoaderInterface $loader, ContainerBuilder $builder): void
    {
        // Default MicroKernelTrait behavior (KernelTrait::configureContainer).
        $configDir = preg_replace('{/config$}', '/{config}', $this->getConfigDir());

        $container->import($configDir.'/{packages}/*.{php,yaml}');
        $container->import($configDir.'/{packages}/'.$this->environment.'/*.{php,yaml}');
        $container->import($configDir.'/services.yaml');
        $container->import($configDir.'/{services}_'.$this->environment.'.yaml');

        // rebuild the container (dev) when config.json changes
        if (is_file($configFile = $this->resolveConfigFile())) {
            $builder->addResource(new FileResource($configFile));
        }
    }

    // the repository root: config.json, skills/ and translations/ live next to api/, not inside it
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

    private function resolveConfigFile(): string
    {
        return AdaConfig::resolvePath($this->getRootDir(), $this->environment, AdaConfig::readEnvOverride('ADA_CONFIG_PATH'));
    }
}
