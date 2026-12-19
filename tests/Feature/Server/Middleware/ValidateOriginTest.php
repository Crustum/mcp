<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Crustum\Mcp\Controller\ServerController;
use Crustum\Mcp\Server\Middleware\ValidateOrigin;
use Crustum\Mcp\Server\Registrar;
use Crustum\Mcp\Test\Fixtures\ExampleServer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Dispatch a request through the origin middleware onto the MCP server stack.
 *
 * Non-POST requests are answered with 405, mirroring the connected MCP web
 * routes that reject every method but POST.
 *
 * @param string $method HTTP method
 * @param array<string, mixed> $message JSON-RPC message
 * @param array<string, string> $headers HTTP headers
 * @return \Cake\Http\Response
 */
function validateOriginRequest(string $method, array $message, array $headers = []): Response
{
    $environment = [
        'REQUEST_METHOD' => $method,
    ];

    foreach ($headers as $name => $value) {
        $environment['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $serverRequest = (new ServerRequest([
        'url' => '/mcp/test',
        'environment' => $environment,
        'input' => json_encode($message, JSON_THROW_ON_ERROR),
        'params' => [
            'serverUri' => 'mcp/test',
        ],
    ]))->withParsedBody($message);

    $handler = new class ($serverRequest, $method) implements RequestHandlerInterface
    {
        public function __construct(
            private readonly ServerRequestInterface $serverRequest,
            private readonly string $method,
        ) {
        }

        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            if ($this->method !== 'POST') {
                return (new Response())
                    ->withStatus(405)
                    ->withHeader('Allow', 'POST');
            }

            $controller = new ServerController($this->serverRequest);
            $controller->setResponse(new Response());

            $response = $controller->handle();

            return $response instanceof Response ? $response : new Response();
        }
    };

    $middleware = new ValidateOrigin();

    $response = $middleware->process($serverRequest, $handler);

    return $response instanceof Response ? $response : new Response();
}

beforeEach(function (): void {
    Registrar::getInstance()->registerWeb('/mcp/test', ExampleServer::class);
});

afterEach(function (): void {
    Registrar::setInstance(null);
});

it('accepts a request without an origin header', function (): void {
    $message = listToolsMessage();

    $response = validateOriginRequest('POST', $message, mcpHeaders($message));

    expect($response->getStatusCode())->toBe(200);
});

it('accepts a request from an allowed origin', function (string $origin): void {
    Configure::write('App.fullBaseUrl', 'https://app.test/');

    $message = listToolsMessage();

    $response = validateOriginRequest('POST', $message, [...mcpHeaders($message), 'Origin' => $origin]);

    expect($response->getStatusCode())->toBe(200);
})->with([
    'application url' => 'https://app.test',
    'application url with default port' => 'https://APP.test:443',
    'localhost' => 'http://localhost:6274',
    'ipv4 loopback' => 'http://127.0.0.1:8000',
    'ipv6 loopback' => 'http://[::1]:3000',
]);

it('rejects a request from an origin that is not allowed', function (string $origin): void {
    Configure::write('App.fullBaseUrl', 'https://app.test');

    $message = listToolsMessage();

    $response = validateOriginRequest('POST', $message, [...mcpHeaders($message), 'Origin' => $origin]);

    expect($response->getStatusCode())->toBe(403);
    expect(json_decode((string)$response->getBody(), true))->toEqual([
        'jsonrpc' => '2.0',
        'error' => [
            'code' => -32600,
            'message' => 'Forbidden: The request origin is not allowed.',
        ],
    ]);
})->with([
    'foreign host' => 'https://evil.example',
    'subdomain of application' => 'https://evil.app.test',
    'different scheme' => 'http://app.test',
    'different port' => 'https://app.test:8443',
    'opaque origin' => 'null',
    'unsupported scheme' => 'file://app.test',
]);

it('rejects a rebinding request whose host matches its origin', function (): void {
    Configure::write('App.fullBaseUrl', 'https://app.test');

    $message = listToolsMessage();

    $response = validateOriginRequest('POST', $message, [...mcpHeaders($message), 'Origin' => 'http://evil.example']);

    expect($response->getStatusCode())->toBe(403);
});

it('accepts a request from a configured origin', function (): void {
    Configure::write('Mcp.allowed_origins', ['https://client.example/']);

    $message = listToolsMessage();

    expect(validateOriginRequest('POST', $message, [...mcpHeaders($message), 'Origin' => 'https://client.example'])->getStatusCode())->toBe(200);
    expect(validateOriginRequest('POST', $message, [...mcpHeaders($message), 'Origin' => 'https://evil.example'])->getStatusCode())->toBe(403);
});

it('accepts a configured origin given as a string', function (): void {
    Configure::write('Mcp.allowed_origins', 'https://client.example');

    $message = listToolsMessage();

    expect(validateOriginRequest('POST', $message, [...mcpHeaders($message), 'Origin' => 'https://client.example'])->getStatusCode())->toBe(200);
    expect(validateOriginRequest('POST', $message, [...mcpHeaders($message), 'Origin' => 'https://evil.example'])->getStatusCode())->toBe(403);
});

it('ignores configured origins that are not strings', function (): void {
    Configure::write('Mcp.allowed_origins', [null, 42, 'https://client.example']);

    $message = listToolsMessage();

    expect(validateOriginRequest('POST', $message, [...mcpHeaders($message), 'Origin' => 'https://client.example'])->getStatusCode())->toBe(200);
    expect(validateOriginRequest('POST', $message, [...mcpHeaders($message), 'Origin' => 'https://evil.example'])->getStatusCode())->toBe(403);
});

it('accepts any origin when all origins are allowed', function (): void {
    Configure::write('Mcp.allowed_origins', ['*']);

    $message = listToolsMessage();

    $response = validateOriginRequest('POST', $message, [...mcpHeaders($message), 'Origin' => 'https://evil.example']);

    expect($response->getStatusCode())->toBe(200);
});

it('validates the origin on get and delete requests', function (string $method): void {
    $message = [];

    expect(validateOriginRequest($method, $message, ['Origin' => 'https://evil.example'])->getStatusCode())->toBe(403);
    expect(validateOriginRequest($method, $message)->getStatusCode())->toBe(405);
})->with(['GET', 'DELETE']);
