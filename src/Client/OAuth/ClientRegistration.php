<?php
declare(strict_types=1);

namespace Crustum\Mcp\Client\OAuth;

use Crustum\Mcp\Client\OAuth\Enums\TokenEndpointAuthMethod;
use SensitiveParameter;

/**
 * Dynamic OAuth client registration result.
 */
class ClientRegistration
{
    /**
     * Create a client registration result.
     *
     * @param string $clientId Registered client identifier
     * @param string|null $clientSecret Registered client secret
     * @param \Crustum\Mcp\Client\OAuth\Enums\TokenEndpointAuthMethod|null $tokenEndpointAuthMethod Token endpoint auth method the server selected
     */
    public function __construct(
        public string $clientId,
        #[SensitiveParameter]
        public ?string $clientSecret = null,
        public ?TokenEndpointAuthMethod $tokenEndpointAuthMethod = null,
    ) {
    }
}
