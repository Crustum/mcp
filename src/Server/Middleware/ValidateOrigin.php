<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Middleware;

use Cake\Http\Response;
use Crustum\Mcp\Enums\ErrorCode;
use Crustum\Mcp\Server\ServerUrl;
use Crustum\Mcp\Support\McpConfig;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Rejects MCP web requests whose Origin header is not allowed.
 */
class ValidateOrigin implements MiddlewareInterface
{
    /**
     * @inheritDoc
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $origin = $request->getHeaderLine('Origin');

        if (!$request->hasHeader('Origin') || $this->allowed($origin)) {
            return $handler->handle($request);
        }

        $response = (new Response())
            ->withStatus(403)
            ->withType('application/json');

        $response->getBody()->write((string)json_encode([
            'jsonrpc' => '2.0',
            'error' => [
                'code' => ErrorCode::INVALID_REQUEST->value,
                'message' => 'Forbidden: The request origin is not allowed.',
            ],
        ]));

        return $response;
    }

    /**
     * Determine whether a request origin is allowed.
     *
     * @param string $origin Request origin header value
     * @return bool
     */
    protected function allowed(string $origin): bool
    {
        $origin = $this->normalize($origin);

        if ($origin === null) {
            return false;
        }

        if (in_array(parse_url($origin, PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true)) {
            return true;
        }

        $configured = McpConfig::read('allowed_origins', []);

        if (!is_array($configured)) {
            $configured = [$configured];
        }

        $configured = array_filter($configured, is_string(...));

        if (in_array('*', $configured, true)) {
            return true;
        }

        $allowed = array_map($this->normalize(...), [ServerUrl::current(), ...$configured]);

        return in_array($origin, $allowed, true);
    }

    /**
     * Normalize an origin to a comparable scheme-host-port string.
     *
     * @param string $origin Origin header value
     * @return string|null
     */
    protected function normalize(string $origin): ?string
    {
        $parts = parse_url(strtolower(trim($origin)));

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || !in_array($parts['scheme'], ['http', 'https'], true)) {
            return null;
        }

        $port = $parts['port'] ?? null;

        if ($port === ($parts['scheme'] === 'https' ? 443 : 80)) {
            $port = null;
        }

        return $parts['scheme'] . '://' . $parts['host'] . ($port === null ? '' : ':' . $port);
    }
}
