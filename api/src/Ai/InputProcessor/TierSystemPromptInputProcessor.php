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

namespace App\Ai\InputProcessor;

use App\Ai\Platform\RoutingPlatform;
use App\Ai\Tier\ConfiguredTiers;
use App\Config\AdaConfig;
use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessor\SystemPromptInputProcessor;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\AiBundle\DependencyInjection\FilePromptTemplateFactory;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The system prompt of the tier (resources/prompt/assistant.md, or its compact form for a model
 * that asked for it), written by the vendor processor the bundle would have wired per agent.
 */
#[AsInputProcessor(priority: -30)]
final readonly class TierSystemPromptInputProcessor implements InputProcessorInterface
{
    private SystemPromptInputProcessor $standard;
    private SystemPromptInputProcessor $compact;

    public function __construct(
        private ConfiguredTiers $tiers,
        #[Autowire('%kernel.project_dir%/resources/prompt')]
        string $promptDir,
    ) {
        $this->standard = new SystemPromptInputProcessor(FilePromptTemplateFactory::create($promptDir.'/'.AdaConfig::promptFile(false)));
        $this->compact = new SystemPromptInputProcessor(FilePromptTemplateFactory::create($promptDir.'/'.AdaConfig::promptFile(true)));
    }

    public function processInput(Input $input): void
    {
        $name = $input->getOptions()[RoutingPlatform::TIER_OPTION] ?? null;
        $tier = \is_string($name) ? $this->tiers->get($name) : null;

        (true === $tier?->compactPrompt ? $this->compact : $this->standard)->processInput($input);
    }
}
