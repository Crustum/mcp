<?php
declare(strict_types=1);

use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Crustum\Mcp\Server\Middleware\ValidateMcpHeaders;
use Crustum\Mcp\Server\Registrar;
use Crustum\Mcp\Test\Fixtures\ExampleServer;
use Crustum\Mcp\Controller\ServerController;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Dispatch a JSON-RPC message through the MCP middleware + server stack.
 *
 * @param array<string, mixed> $message JSON-RPC message
 * @param array<string, string> $headers HTTP headers
 * @return \Cake\Http\Response
 */
function validateHeadersPost(array $message, array $headers = []): Response
{
    $environment = [
        'REQUEST_METHOD' => 'POST',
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

    $handler = new class ($serverRequest) implements RequestHandlerInterface
    {
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            $controller = new ServerController($request);
            $controller->setResponse(new Response());

            $response = $controller->handle();

            return $response instanceof Response ? $response : new Response();
        }
    };

    $middleware = new ValidateMcpHeaders();

    $response = $middleware->process($serverRequest, $handler);

    return $response instanceof Response ? $response : new Response();
}

beforeEach(function (): void {
    Registrar::getInstance()->registerWeb('/mcp/test', ExampleServer::class);
});

afterEach(function (): void {
    Registrar::setInstance(null);
});

it('accepts a request whose headers mirror the body', function (): void {
    $message = callToolMessage();

    $response = validateHeadersPost($message, mcpHeaders($message));

    expect($response->getStatusCode())->toBe(200);
});

it('rejects a base64 name header that decodes to invalid UTF-8', function (): void {
    $message = callToolMessage();

    $response = validateHeadersPost($message, [
        ...mcpHeaders($message),
        'Mcp-Name' => '=?base64?/w==?=',
    ]);

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true)['error'])->toEqual([
        'code' => -32020,
        'message' => "Header mismatch: The [Mcp-Name] header value [=?base64?/w==?=] does not match the request body value [{$message['params']['name']}].",
    ]);
});

it('rejects a header carrying invalid UTF-8 bytes', function (string $header): void {
    $message = callToolMessage();

    $response = validateHeadersPost($message, [
        ...mcpHeaders($message),
        $header => "\xFF",
    ]);

    expect($response->getStatusCode())->toBe(400);

    expect(json_decode((string)$response->getBody(), true)['error'])->toEqual([
        'code' => -32020,
        'message' => "Header mismatch: The [{$header}] header value contains invalid characters.",
    ]);
})->with(['MCP-Protocol-Version', 'Mcp-Method', 'Mcp-Name']);

it('quotes a non-ASCII name header decoded in the mismatch message', function (): void {
    $message = callToolMessage();

    $response = validateHeadersPost($message, [
        ...mcpHeaders($message),
        'Mcp-Name' => '=?base64?SGVsbG8sIOS4lueVjA==?=',
    ]);

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true)['error']['message'])->toBe(
        "Header mismatch: The [Mcp-Name] header value [Hello, 世界] does not match the request body value [{$message['params']['name']}]."
    );
});

it('encodes a decoded name header carrying control characters in the mismatch message', function (): void {
    $message = callToolMessage();

    $response = validateHeadersPost($message, [
        ...mcpHeaders($message),
        'Mcp-Name' => '=?base64?' . base64_encode("a\nb") . '?=',
    ]);

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true)['error']['message'])->toBe(
        'Header mismatch: The [Mcp-Name] header value [=?base64?' . base64_encode("a\nb") . '?=] does not match the request body value [' . $message['params']['name'] . '].'
    );
});

it('rejects a request missing a required header', function (string $header): void {
    $message = callToolMessage();
    $headers = mcpHeaders($message);
    unset($headers[$header]);

    $response = validateHeadersPost($message, $headers);

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true))->toEqual([
        'jsonrpc' => '2.0',
        'id' => $message['id'],
        'error' => [
            'code' => -32020,
            'message' => "Header mismatch: The [{$header}] header is required.",
        ],
    ]);
})->with(['MCP-Protocol-Version', 'Mcp-Method', 'Mcp-Name']);

it('rejects a request whose header contradicts the body', function (): void {
    $message = callToolMessage();

    $response = validateHeadersPost($message, [
        ...mcpHeaders($message),
        'Mcp-Name' => 'some-other-tool',
    ]);

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true)['error'])->toEqual([
        'code' => -32020,
        'message' => "Header mismatch: The [Mcp-Name] header value [some-other-tool] does not match the request body value [{$message['params']['name']}].",
    ]);
});

it('rejects a protocol version header that contradicts the body meta', function (): void {
    $message = listToolsMessage();

    $response = validateHeadersPost($message, [
        ...mcpHeaders($message),
        'MCP-Protocol-Version' => '2025-11-25',
    ]);

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true)['error']['code'])->toBe(-32020);
});

it('decodes a base64 sentinel name header before comparing it', function (): void {
    $message = callToolMessage();

    $response = validateHeadersPost($message, [
        ...mcpHeaders($message),
        'Mcp-Name' => '=?base64?' . base64_encode((string)$message['params']['name']) . '?=',
    ]);

    expect($response->getStatusCode())->toBe(200);
});

it('ignores whitespace surrounding a header value', function (string $header): void {
    $message = callToolMessage();
    $headers = mcpHeaders($message);

    $headers[$header] = " \t{$headers[$header]}  ";

    $response = validateHeadersPost($message, $headers);

    expect($response->getStatusCode())->toBe(200);
})->with(['MCP-Protocol-Version', 'Mcp-Method', 'Mcp-Name']);

it('rejects a request without metadata that sends a stateless protocol version header', function (): void {
    $message = ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'server/discover', 'params' => []];

    $response = validateHeadersPost($message, mcpHeaders($message));

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true))->toEqual([
        'jsonrpc' => '2.0',
        'id' => 3,
        'error' => [
            'code' => -32602,
            'message' => 'Invalid params: The request [_meta] is missing the required [io.modelcontextprotocol/protocolVersion] member.',
        ],
    ]);
});

it('answers the removed lifecycle methods with a 404 on a stateless request', function (string $method): void {
    $message = [
        'jsonrpc' => '2.0',
        'id' => 9,
        'method' => $method,
        'params' => ['_meta' => protocolMeta()],
    ];

    $response = validateHeadersPost($message, mcpHeaders($message));

    expect($response->getStatusCode())->toBe(404);
    expect(json_decode((string)$response->getBody(), true)['error'])->toEqual([
        'code' => -32601,
        'message' => "The method [{$method}] was not found.",
    ]);
})->with(['initialize', 'ping']);

it('does not require a name header for methods without a named target', function (): void {
    $message = listToolsMessage();

    $response = validateHeadersPost($message, mcpHeaders($message));

    expect($response->getStatusCode())->toBe(200);
    expect(mcpHeaders($message))->not->toHaveKey('Mcp-Name');
});

it('answers an unsupported protocol version with a 400', function (): void {
    $message = listToolsMessage();
    $message['params']['_meta']['io.modelcontextprotocol/protocolVersion'] = '2025-11-25';

    $response = validateHeadersPost($message, [
        ...mcpHeaders($message),
        'MCP-Protocol-Version' => '2025-11-25',
    ]);

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true)['error'])->toEqual([
        'code' => -32022,
        'message' => 'Unsupported protocol version',
        'data' => [
            'supported' => ['2026-07-28'],
            'requested' => '2025-11-25',
        ],
    ]);
});

it('answers missing protocol metadata with a 400', function (): void {
    $message = listToolsMessage();
    unset($message['params']['_meta']['io.modelcontextprotocol/clientCapabilities']);

    $response = validateHeadersPost($message, mcpHeaders($message));

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true)['error']['code'])->toBe(-32602);
});

it('answers an unknown method with a 404', function (): void {
    $message = [
        'jsonrpc' => '2.0',
        'id' => 9,
        'method' => 'unknown/method',
        'params' => ['_meta' => protocolMeta()],
    ];

    $response = validateHeadersPost($message, mcpHeaders($message));

    expect($response->getStatusCode())->toBe(404);
    expect(json_decode((string)$response->getBody(), true)['error']['code'])->toBe(-32601);
});

it('requires the protocol version header even when the body omits the meta member', function (): void {
    $message = listToolsMessage();
    unset($message['params']['_meta']['io.modelcontextprotocol/protocolVersion']);

    $headers = mcpHeaders($message);
    unset($headers['MCP-Protocol-Version']);

    $response = validateHeadersPost($message, $headers);

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true)['error'])->toEqual([
        'code' => -32020,
        'message' => 'Header mismatch: The [MCP-Protocol-Version] header is required.',
    ]);
});

it('skips header validation for a legacy request without protocol metadata', function (): void {
    $message = ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list', 'params' => []];

    $response = validateHeadersPost($message);

    expect($response->getStatusCode())->toBe(200);
    expect(json_decode((string)$response->getBody(), true)['result']['tools'])->not->toBeEmpty();
});

it('requires the name header even when the body carries no usable name', function (): void {
    $message = callToolMessage();
    $message['params']['name'] = 123;

    $headers = mcpHeaders($message);
    unset($headers['Mcp-Name']);

    $response = validateHeadersPost($message, $headers);

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true)['error'])->toEqual([
        'code' => -32020,
        'message' => 'Header mismatch: The [Mcp-Name] header is required.',
    ]);
});

it('does not decode the base64 sentinel on headers other than the name', function (): void {
    $message = callToolMessage();

    $response = validateHeadersPost($message, [
        ...mcpHeaders($message),
        'Mcp-Method' => '=?base64?' . base64_encode('tools/call') . '?=',
    ]);

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true)['error'])->toEqual([
        'code' => -32020,
        'message' => 'Header mismatch: The [Mcp-Method] header value [=?base64?' . base64_encode('tools/call') . '?=] does not match the request body value [tools/call].',
    ]);
});

it('answers an internal error with a 500', function (): void {
    config(['debug' => false]);

    $message = listToolsMessage();

    $response = validateHeadersPost($message, mcpHeaders($message));

    expect($response->getStatusCode())->toBe(200);
});

it('serves tools after the legacy initialize handshake', function (string $version, bool $withHeader): void {
    $initialize = [...initializeMessage(), 'params' => [
        'protocolVersion' => $version,
        'capabilities' => (object)[],
        'clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
    ]];

    $response = validateHeadersPost($initialize);

    expect($response->getStatusCode())->toBe(200);
    expect(json_decode((string)$response->getBody(), true)['result']['protocolVersion'])->toBe($version);

    $headers = $withHeader ? ['MCP-Protocol-Version' => $version] : [];

    $response = validateHeadersPost(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $headers);

    expect($response->getStatusCode())->toBe(202);

    $response = validateHeadersPost(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list', 'params' => []], $headers);

    expect($response->getStatusCode())->toBe(200);
    expect(array_column(json_decode((string)$response->getBody(), true)['result']['tools'], 'name'))->toContain('say-hi-tool');

    $message = callToolMessage();
    unset($message['params']['_meta']);

    $response = validateHeadersPost($message, $headers);

    expect($response->getStatusCode())->toBe(200);
    expect(json_decode((string)$response->getBody(), true)['result']['content'][0]['text'])->toBe('Hello, John Doe!');
})->with(['2025-11-25', '2025-06-18', '2025-03-26'])->with([true, false]);

it('answers a legacy request carrying an unsupported protocol version header with a 400', function (): void {
    $message = ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list', 'params' => []];

    $response = validateHeadersPost($message, [
        'MCP-Protocol-Version' => '1900-01-01',
    ]);

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true))->toEqual([
        'jsonrpc' => '2.0',
        'id' => 3,
        'error' => [
            'code' => -32022,
            'message' => 'Unsupported protocol version',
            'data' => [
                'supported' => ['2025-11-25', '2025-06-18', '2025-03-26'],
                'requested' => '1900-01-01',
            ],
        ],
    ]);
});

it('answers a legacy request carrying an invalid UTF-8 protocol version header with a 400', function (): void {
    $message = ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list', 'params' => []];

    $response = validateHeadersPost($message, [
        'MCP-Protocol-Version' => "\xFF",
    ]);

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true))->toEqual([
        'jsonrpc' => '2.0',
        'id' => 3,
        'error' => [
            'code' => -32022,
            'message' => 'Unsupported protocol version',
            'data' => [
                'supported' => ['2025-11-25', '2025-06-18', '2025-03-26'],
                'requested' => '=?base64?/w==?=',
            ],
        ],
    ]);
});

it('rejects a legacy request whose method or name headers do not match the body', function (array $headers, string $error): void {
    $message = callToolMessage();
    unset($message['params']['_meta']);

    $response = validateHeadersPost($message, [...$headers, 'MCP-Protocol-Version' => '2025-11-25']);

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true)['error'])->toEqual(['code' => -32020, 'message' => $error]);
})->with([
    'name' => [['Mcp-Method' => 'tools/call', 'Mcp-Name' => 'other-tool'], 'Header mismatch: The [Mcp-Name] header value [other-tool] does not match the request body value [say-hi-tool].'],
    'method' => [['Mcp-Method' => 'tools/list'], 'Header mismatch: The [Mcp-Method] header value [tools/list] does not match the request body value [tools/call].'],
]);

it('serves a legacy request whose method and name headers match the body', function (): void {
    $message = callToolMessage();
    unset($message['params']['_meta']);

    $response = validateHeadersPost($message, ['Mcp-Method' => 'tools/call', 'Mcp-Name' => 'say-hi-tool']);

    expect($response->getStatusCode())->toBe(200);
    expect(json_decode((string)$response->getBody(), true)['result']['content'][0]['text'])->toBe('Hello, John Doe!');
});

it('validates the name header of task requests against the task id', function (string $method): void {
    $message = [
        'jsonrpc' => '2.0',
        'id' => 7,
        'method' => $method,
        'params' => ['taskId' => 'task-123', '_meta' => protocolMeta()],
    ];

    expect(mcpHeaders($message))->toHaveKey('Mcp-Name', 'task-123');

    $response = validateHeadersPost($message, mcpHeaders($message));

    expect($response->getStatusCode())->toBe(404);
    expect(json_decode((string)$response->getBody(), true)['error']['code'])->toBe(-32601);

    $response = validateHeadersPost($message, [...mcpHeaders($message), 'Mcp-Name' => 'task-456']);

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true)['error'])->toEqual([
        'code' => -32020,
        'message' => 'Header mismatch: The [Mcp-Name] header value [task-456] does not match the request body value [task-123].',
    ]);

    $headers = mcpHeaders($message);
    unset($headers['Mcp-Name']);

    $response = validateHeadersPost($message, $headers);

    expect($response->getStatusCode())->toBe(400);
    expect(json_decode((string)$response->getBody(), true)['error']['message'])->toBe('Header mismatch: The [Mcp-Name] header is required.');
})->with(['tasks/get', 'tasks/update', 'tasks/cancel']);
