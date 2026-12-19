<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\OAuth;

/**
 * OAuth backend contract for MCP servers.
 *
 * Each backend knows how to advertise scopes, resolve authorization
 * endpoints, and whether it supports dynamic client registration.
 */
interface OAuthBackendInterface
{
    /**
     * Backend key (`tessera`, `cakedc`, `custom`).
     *
     * @return string
     */
    public function key(): string;

    /**
     * Ensure the MCP scope is registered with the backend when applicable.
     *
     * No-op for backends where scope registries live with the host issuer.
     *
     * @return array<string, string>
     */
    public function ensureScope(): array;

    /**
     * Resolve the authorization endpoint URL.
     *
     * @return string
     */
    public function authorizationEndpoint(): string;

    /**
     * Resolve the token endpoint URL.
     *
     * @return string
     */
    public function tokenEndpoint(): string;

    /**
     * Whether this backend supports dynamic client registration.
     *
     * @return bool
     */
    public function supportsDynamicRegistration(): bool;

    /**
     * Scopes advertised in OAuth metadata.
     *
     * @return list<string>
     */
    public function advertisedScopes(): array;

    /**
     * Scopes a bearer token must carry to pass MCP route middleware.
     *
     * @return list<string>
     */
    public function requiredScopes(): array;
}
