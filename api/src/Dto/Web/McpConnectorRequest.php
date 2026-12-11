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

use App\Enum\McpAuthMode;
use App\Enum\McpOAuthClientMode;
use App\Enum\PrivacyLevel;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Payload of `POST /api/web/connectors` and `PUT /api/web/connectors/{id}`. The URL, the header
 * values and the OAuth client secret are secrets that are never returned: an update that leaves
 * them out (or sends an empty value) keeps the stored ones.
 */
final readonly class McpConnectorRequest
{
    /**
     * @param array<string, string>|null $headers name => value, at most four; absent = unchanged
     */
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 100)]
        public string $label,
        #[Assert\Url(protocols: ['https', 'http'], message: 'mcp_connector.form.url_invalid')]
        public ?string $url = null,
        #[SerializedName('auth_mode')]
        public McpAuthMode $authMode = McpAuthMode::NONE,
        #[Assert\Count(max: 4, maxMessage: 'mcp_connector.form.headers_invalid')]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: 2000)])]
        public ?array $headers = null,
        public PrivacyLevel $privacy = PrivacyLevel::PRIVATE,
        #[SerializedName('oauth_client_mode')]
        public ?McpOAuthClientMode $oauthClientMode = null,
        #[SerializedName('oauth_client_id')]
        #[Assert\Length(max: 255)]
        public ?string $oauthClientId = null,
        #[SerializedName('oauth_client_secret')]
        #[Assert\Length(max: 255)]
        public ?string $oauthClientSecret = null,
    ) {
    }
}
