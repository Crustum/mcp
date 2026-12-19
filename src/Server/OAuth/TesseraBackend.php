<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\OAuth;

use Cake\Routing\Router;
use Crustum\Mcp\Server\Registrar;
use Crustum\Mcp\Server\ServerUrl;
use Crustum\Mcp\Support\McpConfig;
use Crustum\Tessera\Tessera;
use Throwable;

/**
 * Tessera OAuth backend.
 *
 * Default backend. Registers the `mcp:use` scope with Tessera and
 * resolves endpoints from Tessera route names when available.
 */
final class TesseraBackend implements OAuthBackendInterface
{
    /**
     * Backend key.
     *
     * @return string
     */
    public function key(): string
    {
        return Registrar::BACKEND_TESSERA;
    }

    /**
     * Ensure the MCP OAuth scope is registered with Tessera.
     *
     * @return array<string, string>
     */
    public function ensureScope(): array
    {
        if (!class_exists(Tessera::class)) {
            return [];
        }

        /** @var class-string $tessera */
        $tessera = Tessera::class;
        $current = (array)$tessera::$scopes;

        if (!array_key_exists(Registrar::OAUTH_SCOPE, $current)) {
            $current[Registrar::OAUTH_SCOPE] = 'Use MCP server';
            $tessera::tokensCan($current);
        }

        /** @var array<string, string> $current */
        return $current;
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

        try {
            return Router::url(['_name' => 'tessera:authorizations.authorize'], true);
        } catch (Throwable) {
            return ServerUrl::forPath('oauth/authorize');
        }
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

        try {
            return Router::url(['_name' => 'tessera:token'], true);
        } catch (Throwable) {
            return ServerUrl::forPath('oauth/token');
        }
    }

    /**
     * Whether this backend supports dynamic client registration.
     *
     * @return bool
     */
    public function supportsDynamicRegistration(): bool
    {
        return true;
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
}
