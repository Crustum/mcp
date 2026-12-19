<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\OAuth;

use Cake\Core\Configure;
use Cake\Routing\Router;
use CakeDC\OAuthServer\OAuthServer;
use Crustum\Mcp\Server\Registrar;
use Crustum\Mcp\Server\ServerUrl;
use Crustum\Mcp\Support\McpConfig;
use Throwable;

/**
 * CakeDC OAuth backend.
 *
 * Scopes live in `OAuthServer.resources` owned by `cakedc/cakephp-oauth-server`.
 * This backend never writes client rows and never requires Tessera classes.
 * All CakeDC class references stay behind `class_exists` guards.
 */
final class CakeDcBackend implements OAuthBackendInterface
{
    /**
     * Fully qualified CakeDC entry class name.
     *
     * @var string
     */
    public const OAUTH_SERVER_CLASS = OAuthServer::class;

    /**
     * Backend key.
     *
     * @return string
     */
    public function key(): string
    {
        return Registrar::BACKEND_CAKEDC;
    }

    /**
     * No-op for CakeDC backends.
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

        if ($this->isAvailable()) {
            try {
                return Router::url(['_name' => 'oauth.authorize'], true);
            } catch (Throwable) {
            }

            try {
                return Router::url(['plugin' => 'CakeDC/OAuthServer', 'controller' => 'OAuth', 'action' => 'authorize'], true);
            } catch (Throwable) {
            }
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

        if ($this->isAvailable()) {
            try {
                return Router::url(['_name' => 'oauth.token'], true);
            } catch (Throwable) {
            }

            try {
                return Router::url(['plugin' => 'CakeDC/OAuthServer', 'controller' => 'OAuth', 'action' => 'token'], true);
            } catch (Throwable) {
            }
        }

        return ServerUrl::forPath('oauth/token');
    }

    /**
     * Whether this backend supports dynamic client registration.
     *
     * Dynamic registration is owned by CakeDC itself. MCP does not mint clients here.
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
     * Explicit `Mcp.oauth.scopes` wins. Otherwise read scopes of the
     * configured MCP resource from `OAuthServer.resources`.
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

        $fromResource = $this->resourceScopes();
        if ($fromResource !== []) {
            return $fromResource;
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
     * Whether the CakeDC plugin is installed.
     *
     * @return bool
     */
    public function isAvailable(): bool
    {
        return class_exists(self::OAUTH_SERVER_CLASS);
    }

    /**
     * Configured MCP resource identifier for CakeDC validation.
     *
     * @return string|null
     */
    public function resource(): ?string
    {
        $resource = McpConfig::read('oauth.resource');
        if (is_string($resource) && $resource !== '') {
            return $resource;
        }

        return null;
    }

    /**
     * Read scopes of the configured MCP resource from host config.
     *
     * @return list<string>
     */
    protected function resourceScopes(): array
    {
        $resource = $this->resource();
        $resources = Configure::read('OAuthServer.resources');
        if (!is_array($resources)) {
            return [];
        }

        if ($resource !== null) {
            $entry = $resources[$resource] ?? null;
            if (is_array($entry) && isset($entry['scopes']) && is_array($entry['scopes'])) {
                return array_values(array_unique(array_filter(
                    array_keys($entry['scopes']),
                    static fn(mixed $scope): bool => is_string($scope) && $scope !== '',
                )));
            }

            return [];
        }

        $all = [];
        foreach ($resources as $entry) {
            if (!is_array($entry) || !isset($entry['scopes']) || !is_array($entry['scopes'])) {
                continue;
            }
            foreach (array_keys($entry['scopes']) as $scope) {
                if (is_string($scope) && $scope !== '' && !in_array($scope, $all, true)) {
                    $all[] = $scope;
                }
            }
        }

        return $all;
    }
}
