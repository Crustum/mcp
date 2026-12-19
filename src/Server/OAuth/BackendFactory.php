<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\OAuth;

use CakeDC\OAuthServer\OAuthServer;
use Crustum\Mcp\Server\Registrar;
use Crustum\Mcp\Support\McpConfig;
use Crustum\Tessera\Tessera;
use InvalidArgumentException;
use LogicException;

/**
 * Factory for OAuth backends.
 *
 * Mirrors `Crustum\Ai\Support\McpDriver`: explicit `Mcp.oauth.backend` wins,
 * `auto` resolves by installed packages. Defaults to Tessera for BC.
 */
final class BackendFactory
{
    /**
     * Auto-detect backend by installed packages.
     *
     * @var string
     */
    public const AUTO = 'auto';

    /**
     * Fully qualified Tessera entry class name.
     *
     * @var string
     */
    public const TESSERA_CLASS = Tessera::class;

    /**
     * Fully qualified CakeDC entry class name.
     *
     * @var string
     */
    public const CAKEDC_CLASS = OAuthServer::class;

    /**
     * Create the configured OAuth backend.
     *
     * @param string|null $backend Backend key override
     * @return \Crustum\Mcp\Server\OAuth\OAuthBackendInterface
     */
    public static function make(?string $backend = null): OAuthBackendInterface
    {
        return match (self::resolve($backend)) {
            Registrar::BACKEND_CAKEDC => new CakeDcBackend(),
            Registrar::BACKEND_CUSTOM => new CustomBackend(),
            Registrar::BACKEND_TESSERA => new TesseraBackend(),
            default => throw new InvalidArgumentException(
                'Unknown OAuth backend [' . self::resolve($backend) . ']. Allowed backends: tessera, cakedc, custom, auto.',
            ),
        };
    }

    /**
     * Get the configured backend name.
     *
     * Null and empty string mean `auto` for BC.
     *
     * @return string
     */
    public static function backend(): string
    {
        $backend = McpConfig::read('oauth.backend', self::AUTO);

        if ($backend === null) {
            return self::AUTO;
        }

        if (!is_string($backend)) {
            throw new InvalidArgumentException('The "Mcp.oauth.backend" config value must be a string.');
        }

        $backend = strtolower(trim($backend));
        if ($backend === '') {
            return self::AUTO;
        }

        if (!in_array($backend, [Registrar::BACKEND_TESSERA, Registrar::BACKEND_CAKEDC, Registrar::BACKEND_CUSTOM, self::AUTO], true)) {
            throw new InvalidArgumentException(
                'Unknown OAuth backend [' . $backend . ']. Allowed backends: tessera, cakedc, custom, auto.',
            );
        }

        return $backend;
    }

    /**
     * Get the resolved backend after `auto` detection.
     *
     * @param string|null $backend Backend key override
     * @return string
     */
    public static function resolved(?string $backend = null): string
    {
        $key = $backend !== null && trim($backend) !== ''
            ? strtolower(trim($backend))
            : self::backend();

        if ($key === self::AUTO) {
            if (self::isTesseraAvailable()) {
                return Registrar::BACKEND_TESSERA;
            }

            return self::isCakeDcAvailable() ? Registrar::BACKEND_CAKEDC : Registrar::BACKEND_TESSERA;
        }

        if (!in_array($key, [Registrar::BACKEND_TESSERA, Registrar::BACKEND_CAKEDC, Registrar::BACKEND_CUSTOM], true)) {
            throw new InvalidArgumentException(
                'Unknown OAuth backend [' . $key . ']. Allowed backends: tessera, cakedc, custom, auto.',
            );
        }

        return $key;
    }

    /**
     * Resolve the configured backend key.
     *
     * Kept for BC, delegates to `resolved()`.
     *
     * @param string|null $backend Backend key override
     * @return string
     */
    public static function resolve(?string $backend = null): string
    {
        return self::resolved($backend);
    }

    /**
     * Check whether the Tessera package is installed.
     *
     * @return bool
     */
    public static function isTesseraAvailable(): bool
    {
        return class_exists(self::TESSERA_CLASS);
    }

    /**
     * Check whether the CakeDC package is installed.
     *
     * @return bool
     */
    public static function isCakeDcAvailable(): bool
    {
        return class_exists(self::CAKEDC_CLASS);
    }

    /**
     * Check whether the Tessera backend is active.
     *
     * @return bool
     */
    public static function isTessera(): bool
    {
        return self::resolved() === Registrar::BACKEND_TESSERA;
    }

    /**
     * Check whether the CakeDC backend is active.
     *
     * @return bool
     */
    public static function isCakeDc(): bool
    {
        return self::resolved() === Registrar::BACKEND_CAKEDC;
    }

    /**
     * Check whether the custom backend is active.
     *
     * @return bool
     */
    public static function isCustom(): bool
    {
        return self::resolved() === Registrar::BACKEND_CUSTOM;
    }

    /**
     * Require the Tessera backend to be enabled and installed.
     *
     * @return void
     */
    public static function requireTessera(): void
    {
        if (self::isTessera() && self::isTesseraAvailable()) {
            return;
        }

        if (self::backend() === Registrar::BACKEND_TESSERA && !self::isTesseraAvailable()) {
            throw new LogicException(
                'OAuth support requires the `crustum/tessera` package. Install it with `composer require crustum/tessera`.',
            );
        }

        throw new LogicException(
            'OAuth backend is not tessera. Set `Mcp.oauth.backend` to `tessera` and install `crustum/tessera` to use it.',
        );
    }

    /**
     * Require the CakeDC backend to be enabled and installed.
     *
     * @return void
     */
    public static function requireCakeDc(): void
    {
        if (self::isCakeDc() && self::isCakeDcAvailable()) {
            return;
        }

        if (self::backend() === Registrar::BACKEND_CAKEDC && !self::isCakeDcAvailable()) {
            throw new LogicException(
                'OAuth support requires the `cakedc/cakephp-oauth-server` package. Install it with `composer require cakedc/cakephp-oauth-server`.',
            );
        }

        throw new LogicException(
            'OAuth backend is not cakedc. Set `Mcp.oauth.backend` to `cakedc` and install `cakedc/cakephp-oauth-server` to use it.',
        );
    }
}
