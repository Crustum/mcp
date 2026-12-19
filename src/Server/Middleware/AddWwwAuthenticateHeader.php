<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Middleware;

use Cake\Routing\Router;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Adds WWW-Authenticate headers to unauthorized MCP responses.
 */
class AddWwwAuthenticateHeader implements MiddlewareInterface
{
    /**
     * Override for the resource metadata URL in the challenge.
     *
     * @var \Closure|null
     */
    protected static ?Closure $resourceMetadataUrlResolver = null;

    /**
     * Set the resolver for the resource metadata URL in the challenge.
     *
     * @param \Closure|null $callback Resolver callback receiving the request
     * @return void
     */
    public static function resolveResourceMetadataUrlUsing(?Closure $callback): void
    {
        static::$resourceMetadataUrlResolver = $callback;
    }

    /**
     * Process the request and enrich 401 responses with authentication metadata.
     *
     * Only acts on MCP routes (paths starting with /mcp/ or named routes matching mcp.*).
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request Incoming request
     * @param \Psr\Http\Server\RequestHandlerInterface $handler Request handler
     * @return \Psr\Http\Message\ResponseInterface
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        if ($response->getStatusCode() !== 401) {
            return $response;
        }

        if (!$this->isMcpRoute($request)) {
            return $response;
        }

        $url = $this->resourceMetadataUrl($request);

        return $response->withHeader(
            'WWW-Authenticate',
            $url === null
                ? 'Bearer realm="mcp", error="invalid_token"'
                : 'Bearer realm="mcp", resource_metadata="' . $url . '"',
        );
    }

    /**
     * Resolve the resource metadata URL for the challenge.
     *
     * Prefers the configured resolver; otherwise derives the nested metadata
     * route URL from the request path, preserving the request host.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request Incoming request
     * @return string|null
     */
    protected function resourceMetadataUrl(ServerRequestInterface $request): ?string
    {
        if (static::$resourceMetadataUrlResolver instanceof Closure) {
            $url = (static::$resourceMetadataUrlResolver)($request);

            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        $namedRoutes = Router::getRouteCollection()->named();

        if (!array_key_exists('mcp.oauth.protected-resource.nested', $namedRoutes)) {
            return null;
        }

        $path = Router::url([
            '_name' => 'mcp.oauth.protected-resource.nested',
            'path' => ltrim($request->getUri()->getPath(), '/'),
        ], false);

        $host = $request->getUri()->getHost();

        if ($host === '') {
            return Router::url([
                '_name' => 'mcp.oauth.protected-resource.nested',
                'path' => ltrim($request->getUri()->getPath(), '/'),
            ], true);
        }

        $scheme = $request->getUri()->getScheme() !== '' ? $request->getUri()->getScheme() : 'http';
        $port = $request->getUri()->getPort();

        return $scheme . '://' . $host . ($port !== null ? ':' . $port : '') . $path;
    }

    /**
     * Check whether the request targets an MCP route.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request Incoming request
     * @return bool
     */
    private function isMcpRoute(ServerRequestInterface $request): bool
    {
        $path = $request->getUri()->getPath();

        if (str_starts_with($path, '/mcp/')) {
            return true;
        }

        $route = $request->getAttribute('route');

        if ($route === null) {
            return false;
        }

        $name = $route->getName() ?? '';

        return str_starts_with($name, 'mcp.');
    }
}
