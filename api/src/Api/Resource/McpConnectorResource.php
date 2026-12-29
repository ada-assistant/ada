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

namespace App\Api\Resource;

use Symfony\Component\Serializer\Attribute\SerializedName;

final readonly class McpConnectorResource
{
    /**
     * @param 'oauth_now'|'oauth_on_demand'|'none' $authMode
     * @param 'public'|'private'                   $privacy
     * @param 'none'|'connected'|'disconnected'    $connection      `none` = no OAuth involved
     * @param list<string>                         $headerNames     values are secrets and never returned
     * @param 'dynamic'|'manual'|null              $oauthClientMode
     */
    public function __construct(
        public ?int $id,
        public string $label,
        public string $slug,
        // the full URL is a secret: only its host is ever returned
        #[SerializedName('url_host')]
        public ?string $urlHost,
        #[SerializedName('auth_mode')]
        public string $authMode,
        public string $privacy,
        #[SerializedName('allow_terminal')]
        public bool $allowTerminal,
        public string $connection,
        #[SerializedName('header_names')]
        public array $headerNames,
        #[SerializedName('oauth_client_mode')]
        public ?string $oauthClientMode,
        #[SerializedName('oauth_client_id')]
        public ?string $oauthClientId,
        public SourceSyncResource $sync,
        #[SerializedName('created_at')]
        public string $createdAt,
    ) {
    }
}
