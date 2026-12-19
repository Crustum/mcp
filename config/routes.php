<?php
declare(strict_types=1);

use Cake\Routing\RouteBuilder;
use Crustum\Mcp\Server\Registrar;
use Crustum\Mcp\Support\McpConfig;

/**
 * MCP route block.
 *
 * Host applications register MCP servers in config/mcp.php under Mcp.Servers
 * (or under the custom root when the plugin was loaded with `configKey`).
 * Optional config/routes/mcp.php remains available for programmatic registration.
 *
 * OAuth well-known + DCR routes are registered outside the MCP middleware stack.
 */
return static function (RouteBuilder $routes): void {
    if (McpConfig::read('oauth.enabled', true)) {
        $prefix = McpConfig::read('oauth.prefix', 'oauth');
        if (!is_string($prefix) || $prefix === '') {
            $prefix = 'oauth';
        }

        Registrar::getInstance()->oauthRoutes($routes, $prefix);
    }

    $middlewareConfig = McpConfig::read('Middleware', []);
    $middlewareNames = [];

    if (is_array($middlewareConfig)) {
        foreach ($middlewareConfig as $alias => $middleware) {
            if (!is_string($alias)) {
                continue;
            }

            if (!is_array($middleware)) {
                continue;
            }

            if (($middleware['apply'] ?? true) === false) {
                continue;
            }

            $middlewareNames[] = $alias;
        }
    }

    $routes->scope('/', static function (RouteBuilder $builder) use ($middlewareNames): void {
        if ($middlewareNames !== []) {
            $builder->applyMiddleware(...$middlewareNames);
        }

        Registrar::getInstance()->ensureConfigured();
        Registrar::getInstance()->connectAllWebRoutes($builder);

        $appMcpRoutes = CONFIG . 'routes' . DS . 'mcp.php';

        if (is_file($appMcpRoutes)) {
            $register = require $appMcpRoutes;

            if (is_callable($register)) {
                $register($builder);
            }
        }
    });
};
