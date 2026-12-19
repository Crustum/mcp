<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\OAuth;

/**
 * Identity adapter for OAuth principals from any backend.
 *
 * Tessera identities expose `can()`, CakeDC `OAuthIdentity` exposes
 * `hasScope()`. Tools should use this adapter instead of branching
 * on concrete classes.
 */
final class IdentityAdapter
{
    /**
     * Get the principal identifier.
     *
     * @param mixed $identity Authenticated principal
     * @return string|int|null
     */
    public static function identifier(mixed $identity): string|int|null
    {
        if ($identity === null || is_scalar($identity)) {
            return is_scalar($identity) ? $identity : null;
        }

        if (is_object($identity) && method_exists($identity, 'getIdentifier')) {
            $id = $identity->getIdentifier();

            return is_scalar($id) ? $id : null;
        }

        if (is_object($identity) && method_exists($identity, 'getId')) {
            $id = $identity->getId();

            return is_scalar($id) ? $id : null;
        }

        if (is_array($identity) && isset($identity['id']) && is_scalar($identity['id'])) {
            return $identity['id'];
        }

        return null;
    }

    /**
     * Check whether the principal has a scope or permission.
     *
     * Prefers `hasScope()`, falls back to `can()` for Tessera entities.
     *
     * @param mixed $identity Authenticated principal
     * @param string $scope Scope name
     * @return bool
     */
    public static function hasScope(mixed $identity, string $scope): bool
    {
        if ($identity === null) {
            return false;
        }

        if (is_object($identity) && method_exists($identity, 'hasScope')) {
            return (bool)$identity->hasScope($scope);
        }

        if (is_object($identity) && method_exists($identity, 'can')) {
            return (bool)$identity->can($scope);
        }

        if (is_array($identity) && isset($identity['scopes']) && is_array($identity['scopes'])) {
            return in_array($scope, $identity['scopes'], true);
        }

        return false;
    }

    /**
     * Get the display name of the principal when available.
     *
     * @param mixed $identity Authenticated principal
     * @return string|null
     */
    public static function displayName(mixed $identity): ?string
    {
        if ($identity === null) {
            return null;
        }

        if (is_object($identity) && method_exists($identity, 'getDisplayName')) {
            $name = $identity->getDisplayName();

            return is_string($name) ? $name : null;
        }

        if (is_object($identity) && isset($identity->name) && is_string($identity->name)) {
            return $identity->name;
        }

        return null;
    }
}
