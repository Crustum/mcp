<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\OAuth;

use Cake\Core\Configure;
use Crustum\Mcp\Server\Registrar;
use Crustum\Mcp\Server\ServerUrl;
use Crustum\Mcp\Support\McpConfig;

/**
 * Custom OAuth backend.
 *
 * Host-provided issuer with existing clients. The plugin never references
 * private issuer classes; the host validates tokens with its own middleware
 * and only reuses metadata endpoints and scope configuration.
 */
final class CustomBackend implements OAuthBackendInterface
{
    /**
     * Backend key.
     *
     * @return string
     */
    public function key(): string
    {
        return Registrar::BACKEND_CUSTOM;
    }

    /**
     * No-op for custom backends.
     *
     * @return array<string, string>
     */
    public function ensureScope(): array
    {
        return [];
    }

    /**
     * Resolve the authorization endpoint URL.
     *
     * @return string
     */
    public function authorizationEndpoint(): string
    {
        $override = McpConfig::read('oauth.authorization_endpoint');
        if (is_string($override) && $override !== '') {
            return $override;
        }

        return ServerUrl::forPath('oauth/authorize');
    }

    /**
     * Resolve the token endpoint URL.
     *
     * @return string
     */
    public function tokenEndpoint(): string
    {
        $override = McpConfig::read('oauth.token_endpoint');
        if (is_string($override) && $override !== '') {
            return $override;
        }

        return ServerUrl::forPath('oauth/token');
    }

    /**
     * Whether this backend supports dynamic client registration.
     *
     * @return bool
     */
    public function supportsDynamicRegistration(): bool
    {
        return false;
    }

    /**
     * Scopes advertised in OAuth metadata.
     *
     * @return list<string>
     */
    public function advertisedScopes(): array
    {
        $scopes = McpConfig::read('oauth.scopes');
        if (is_array($scopes)) {
            $filtered = array_values(array_filter(
                $scopes,
                static fn(mixed $scope): bool => is_string($scope) && $scope !== '',
            ));
            if ($filtered !== []) {
                return array_values(array_unique($filtered));
            }
        }

        return [Registrar::OAUTH_SCOPE];
    }

    /**
     * Scopes a bearer token must carry to pass MCP route middleware.
     *
     * @return list<string>
     */
    public function requiredScopes(): array
    {
        if (!McpConfig::check('oauth.required_scopes')) {
            return $this->advertisedScopes();
        }

        $scopes = McpConfig::read('oauth.required_scopes');
        if (!is_array($scopes)) {
            return $this->advertisedScopes();
        }

        $filtered = array_values(array_filter(
            $scopes,
            static fn(mixed $scope): bool => is_string($scope) && $scope !== '',
        ));

        return array_values(array_unique($filtered));
    }

    /**
     * Read a value from the host OAuthServer config without a hard dependency.
     *
     * @param string $path Dot path under `OAuthServer`
     * @param mixed $default Default value
     * @return mixed
     */
    public static function readHostConfig(string $path, mixed $default = null): mixed
    {
        return Configure::read('OAuthServer.' . $path, $default);
    }
}
