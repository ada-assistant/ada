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

namespace App\Api\Presenter;

use App\Api\Resource\ApprovalResource;
use App\Entity\ToolApprovalRequest;
use App\Tool\Support\ToolMetadataRegistry;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Shared by the REST payloads and the `approval_request` Mercure event, so both say the same
 * thing. The label is translated here (in the owner's locale) because the worker has no request.
 */
final readonly class ApprovalPresenter
{
    public function __construct(
        private ToolMetadataRegistry $toolMetadataRegistry,
        private TranslatorInterface $translator,
    ) {
    }

    public function present(ToolApprovalRequest $request, ?string $locale): ApprovalResource
    {
        return new ApprovalResource(
            $request->getId(),
            $request->getToolName(),
            $this->translator->trans($request->getToolLabel(), locale: $locale),
            $request->getArgumentsSummary(),
            $request->getArguments(),
            $this->toolMetadataRegistry->isStickyForConversation($request->getToolName()),
            $request->getCreatedAt()?->format(\DATE_ATOM),
        );
    }
}
