<?php
declare(strict_types=1);

use Crustum\Mcp\Enums\IconTheme;
use Crustum\Mcp\Schema\Icon;
use Crustum\Mcp\Server;
use Crustum\Mcp\Server\Attributes\Icon as IconAttribute;
use Crustum\Mcp\Server\Contracts\Method;
use Crustum\Mcp\Server\ServerContext;
use Crustum\Mcp\Test\Fixtures\ArrayTransport;
use Crustum\Mcp\Test\Fixtures\CustomMethodHandler;
use Crustum\Mcp\Test\Fixtures\ExampleServer;
use Crustum\Mcp\Test\Fixtures\ThrowingMethodHandler;
use Crustum\Mcp\Transport\JsonRpcRequest;
use Crustum\Mcp\Transport\JsonRpcResponse;

it('answers the legacy initialize handshake', function (string $version): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'id' => 456,
        'method' => 'initialize',
        'params' => ['protocolVersion' => $version],
    ]);

    ($transport->handler)($payload);

    $response = json_decode((string)$transport->sent[0], true);

    expect($response['id'])->toBe(456)
        ->and($response['result']['protocolVersion'])->toBe($version)
        ->and($response['result']['serverInfo']['name'])->toBe('CakePHP MCP Server')
        ->and($response['result'])->toHaveKeys(['capabilities', 'instructions'])
        ->and($response['result'])->not->toHaveKeys(['resultType', '_meta']);

    ($transport->handler)(json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));

    expect($transport->sent)->toHaveCount(1);

    ($transport->handler)(json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']));

    $response = json_decode((string)$transport->sent[1], true);

    expect(array_column($response['result']['tools'], 'name'))->toContain('say-hi-tool');

    $message = callToolMessage();
    unset($message['params']['_meta']);

    ($transport->handler)(json_encode($message));

    $response = json_decode((string)$transport->sent[2], true);

    expect($response['result']['content'][0]['text'])->toBe('Hello, John Doe!')
        ->and($response['result'])->not->toHaveKeys(['resultType', '_meta']);
})->with(['2025-11-25', '2025-06-18', '2025-03-26']);

it('falls back to the latest legacy version for an unknown initialize version', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'id' => 456,
        'method' => 'initialize',
        'params' => ['protocolVersion' => '2024-11-05'],
    ]);

    ($transport->handler)($payload);

    expect(json_decode((string)$transport->sent[0], true)['result']['protocolVersion'])->toBe('2025-11-25');
});

it('falls back to the latest legacy version for a malformed initialize version', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'id' => 456,
        'method' => 'initialize',
        'params' => ['protocolVersion' => 1],
    ]);

    ($transport->handler)($payload);

    expect(json_decode((string)$transport->sent[0], true)['result']['protocolVersion'])->toBe('2025-11-25');
});

it('serves a legacy request without protocol metadata', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $payload = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []]);

    ($transport->handler)($payload);

    expect(json_decode((string)$transport->sent[0], true)['result']['tools'])->not->toBeEmpty();
});

it('can handle a discover message', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $payload = json_encode(discoverMessage());

    ($transport->handler)($payload);

    $response = json_decode((string)$transport->sent[0], true);

    expect($response)->toEqual(expectedDiscoverResponse());
});

it('rejects a request without the required protocol metadata', function (array $meta, string $message): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/list',
        'params' => ['_meta' => $meta],
    ]);

    ($transport->handler)($payload);

    expect(json_decode((string)$transport->sent[0], true))->toEqual([
        'jsonrpc' => '2.0',
        'id' => 1,
        'error' => [
            'code' => -32602,
            'message' => $message,
        ],
    ]);
})->with([
    'missing version' => [
        ['io.modelcontextprotocol/clientCapabilities' => []],
        'Invalid params: The request [_meta] is missing the required [io.modelcontextprotocol/protocolVersion] member.',
    ],
    'missing capabilities' => [
        ['io.modelcontextprotocol/protocolVersion' => '2026-07-28'],
        'Invalid params: The request [_meta] is missing the required [io.modelcontextprotocol/clientCapabilities] member.',
    ],
    'null version' => [
        [
            'io.modelcontextprotocol/protocolVersion' => null,
            'io.modelcontextprotocol/clientCapabilities' => [],
        ],
        'Invalid params: The request [_meta] is missing the required [io.modelcontextprotocol/protocolVersion] member.',
    ],
    'non-string version' => [
        [
            'io.modelcontextprotocol/protocolVersion' => 123,
            'io.modelcontextprotocol/clientCapabilities' => [],
        ],
        'Invalid params: The request [_meta] is missing the required [io.modelcontextprotocol/protocolVersion] member.',
    ],
    'non-array capabilities' => [
        [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => 'nope',
        ],
        'Invalid params: The request [_meta] is missing the required [io.modelcontextprotocol/clientCapabilities] member.',
    ],
    'list capabilities' => [
        [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => ['elicitation'],
        ],
        'Invalid params: The request [_meta] is missing the required [io.modelcontextprotocol/clientCapabilities] member.',
    ],
]);

it('rejects an unsupported protocol version', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/list',
        'params' => [
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2025-11-25',
                'io.modelcontextprotocol/clientCapabilities' => [],
            ],
        ],
    ]);

    ($transport->handler)($payload);

    expect(json_decode((string)$transport->sent[0], true))->toEqual([
        'jsonrpc' => '2.0',
        'id' => 1,
        'error' => [
            'code' => -32022,
            'message' => 'Unsupported protocol version',
            'data' => [
                'supported' => ['2026-07-28'],
                'requested' => '2025-11-25',
            ],
        ],
    ]);
});

it('can add a capability', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->addCapability('customFeature.enabled', true);
    $server->addCapability('anotherFeature');

    $server->start();

    $payload = json_encode(discoverMessage());

    ($transport->handler)($payload);

    $jsonResponse = $transport->sent[0];

    $capabilities = (fn(): array => $this->capabilities)->call($server);

    $expectedCapabilitiesJson = json_encode(array_merge($capabilities, [
        'customFeature' => [
            'enabled' => true,
        ],
        'anotherFeature' => (object)[],
    ]));

    $this->assertStringContainsString($expectedCapabilitiesJson, $jsonResponse);
});

it('can handle a list tools message', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $payload = json_encode(listToolsMessage());

    ($transport->handler)($payload);

    $response = json_decode((string)$transport->sent[0], true);

    expect($response)->toEqual(expectedListToolsResponse());
});

it('can handle a call tool message', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $payload = json_encode(callToolMessage());

    ($transport->handler)($payload);

    $response = json_decode((string)$transport->sent[0], true);

    expect($response)->toEqual(expectedCallToolResponse());
});

it('can handle a notification message', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'method' => 'notifications/initialized',
    ]);

    ($transport->handler)($payload);

    expect($transport->sent)->toHaveCount(0);
});

it('rejects a request with a null id instead of treating it as a notification', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'id' => null,
        'method' => 'tools/list',
    ]);

    ($transport->handler)($payload);

    expect($transport->sent)->toHaveCount(1);

    $response = json_decode((string)$transport->sent[0], true);

    expect($response['error']['code'])->toBe(-32600)
        ->and($response['error']['message'])->toBe('Invalid Request: The [id] member must be a string, number.')
        ->and($response)->not->toHaveKey('result');
});

it('can handle an unknown method', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'id' => 789,
        'method' => 'unknown/method',
        'params' => ['_meta' => protocolMeta()],
    ]);

    ($transport->handler)($payload);

    $response = json_decode((string)$transport->sent[0], true);

    expect($response)->toEqual([
        'jsonrpc' => '2.0',
        'id' => 789,
        'error' => [
            'code' => -32601,
            'message' => 'The method [unknown/method] was not found.',
        ],
    ]);
});

it('returns protocol errors for invalid parameter shapes', function (mixed $params, string $message): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'id' => 272,
        'method' => 'tools/call',
        'params' => $params,
    ]);

    ($transport->handler)($payload);

    expect(json_decode((string)$transport->sent[0], true))->toEqual([
        'jsonrpc' => '2.0',
        'id' => 272,
        'error' => [
            'code' => -32602,
            'message' => $message,
        ],
    ]);
})->with([
    'top-level params' => ['invalid', 'Invalid params: The [params] member must be an object.'],
    'tool arguments' => [[
        'name' => 'say-hi-tool',
        'arguments' => 'invalid',
        '_meta' => protocolMeta(),
    ], 'Invalid params: The [arguments] member must be an object.'],
]);

it('handles json decode errors', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $invalidJsonPayload = '{"jsonrpc": "2.0", "id": 123, "method": "initialize", "params": {}';

    // Malformed JSON
    ($transport->handler)($invalidJsonPayload);

    expect($transport->sent)->toHaveCount(1);
    $response = json_decode((string)$transport->sent[0], true);

    expect($response)->toBe([
        'jsonrpc' => '2.0',
        'error' => [
            'code' => -32700,
            'message' => 'Parse error: Invalid JSON was received by the server.',
        ],
    ]);
});

it('can handle a custom method message', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->addMethod('custom/method', CustomMethodHandler::class);

    $this->instance(CustomMethodHandler::class, new CustomMethodHandler());

    $server->start();

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'id' => 12345,
        'method' => 'custom/method',
        'params' => ['_meta' => protocolMeta()],
    ]);

    ($transport->handler)($payload);

    expect($transport->sent)->toHaveCount(1);
    $response = json_decode((string)$transport->sent[0], true);

    expect($response)->toEqual([
        'jsonrpc' => '2.0',
        'id' => 12345,
        'result' => [
            'resultType' => 'complete',
            'message' => 'Custom method executed successfully!',
            '_meta' => [
                'io.modelcontextprotocol/serverInfo' => [
                    'name' => 'CakePHP MCP Server',
                    'version' => '0.0.1',
                ],
            ],
        ],
    ]);
});

it('keeps the result type and metadata a method supplied itself', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->addMethod('custom/method', OpinionatedMethodHandler::class);

    $this->instance(OpinionatedMethodHandler::class, new OpinionatedMethodHandler());

    $server->start();

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'custom/method',
        'params' => ['_meta' => protocolMeta()],
    ]);

    ($transport->handler)($payload);

    expect(json_decode((string)$transport->sent[0], true)['result'])->toEqual([
        'resultType' => 'input_required',
        '_meta' => [
            'io.modelcontextprotocol/serverInfo' => [
                'name' => 'CakePHP MCP Server',
                'version' => '0.0.1',
            ],
            'app/trace' => 'abc',
        ],
    ]);
});

it('answers a legacy ping message', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'id' => 789,
        'method' => 'ping',
    ]);

    ($transport->handler)($payload);

    $response = json_decode((string)$transport->sent[0], true);

    expect($response['id'])->toBe(789)
        ->and($response)->not->toHaveKey('error')
        ->and(json_decode((string)$transport->sent[0])->result)->toEqual(new stdClass);
});

it('answers a legacy request without the modern result fields', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    ($transport->handler)(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []]));

    $result = json_decode((string)$transport->sent[0], true)['result'];

    expect($result['tools'])->not->toBeEmpty()
        ->and($result)->not->toHaveKey('resultType')
        ->and($result)->not->toHaveKey('_meta');
});

it('lets addMethod override the built-in initialize handler', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->addMethod('initialize', CustomMethodHandler::class);

    $this->instance(CustomMethodHandler::class, new CustomMethodHandler());

    $server->start();

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'id' => 456,
        'method' => 'initialize',
        'params' => ['_meta' => protocolMeta()],
    ]);

    ($transport->handler)($payload);

    $response = json_decode((string)$transport->sent[0], true);

    expect($response['result']['message'])->toBe('Custom method executed successfully!');
});

it('discovers an empty capability set as a json object', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    (function (): void {
        $this->capabilities = [];
    })->call($server);

    $server->start();

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'id' => 456,
        'method' => 'server/discover',
        'params' => ['_meta' => protocolMeta()],
    ]);

    ($transport->handler)($payload);

    expect((string)$transport->sent[0])->toContain('"capabilities":{}');
});

it('calls boot method on connect', function (): void {
    $transport = new ArrayTransport();

    $server = new class ($transport) extends Server
    {
        public bool $bootCalled = false;

        public function boot(): void
        {
            $this->bootCalled = true;
        }
    };
    $server->start();

    expect($server->bootCalled)->toBeTrue('The boot() method was not called on connect.');
});

it('can handle a tool streaming multiple messages', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $payload = json_encode(callStreamingToolMessage());

    ($transport->handler)($payload);

    $messages = array_map(fn($msg): mixed => json_decode((string)$msg, true), $transport->sent);

    expect($messages)->toEqual(expectedStreamingToolResponse());
});

it('streams a legacy tool call without the modern result fields', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    $message = callStreamingToolMessage();
    unset($message['params']['_meta']);

    ($transport->handler)(json_encode($message));

    $result = json_decode((string)end($transport->sent), true)['result'];

    expect($transport->sent)->toHaveCount(3)
        ->and($result['content'][0]['text'])->toBe('Finished streaming 2 messages.')
        ->and($result)->not->toHaveKeys(['resultType', '_meta']);
});

it('handles capability with non-array existing value', function (): void {
    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    // First set a non-array value
    $server->addCapability('feature');

    // Then try to add a nested capability to it
    $server->addCapability('feature.enabled', true);

    $server->start();

    $payload = json_encode(discoverMessage());

    ($transport->handler)($payload);

    $capabilities = (fn(): array => $this->capabilities)->call($server);

    expect($capabilities['feature'])->toBeArray();
    expect($capabilities['feature']['enabled'])->toBeTrue();
});

it('handles exceptions in debug mode', function (): void {
    config(['debug' => true]);

    $transport = new ArrayTransport();
    $server = new class ($transport) extends Server
    {
        protected array $methods = [
            'test/method' => ThrowingMethodHandler::class,
        ];
    };

    $this->instance(ThrowingMethodHandler::class, new class implements Method
    {
        public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
        {
            throw new Exception('Test exception');
        }
    });

    $server->start();

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'id' => 999,
        'method' => 'test/method',
        'params' => ['_meta' => protocolMeta()],
    ]);

    expect(function () use ($transport, $payload): void {
        ($transport->handler)($payload);
    })->toThrow(Exception::class, 'Test exception');
});

it('handles exceptions in production mode', function (): void {
    config(['debug' => false]);

    $transport = new ArrayTransport();
    $server = new class ($transport) extends Server
    {
        protected array $methods = [
            'test/method' => ThrowingMethodHandler::class,
        ];
    };

    $this->instance(ThrowingMethodHandler::class, new class implements Method
    {
        public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
        {
            throw new Exception('Test exception');
        }
    });

    $server->start();

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'id' => 999,
        'method' => 'test/method',
        'params' => ['_meta' => protocolMeta()],
    ]);

    ($transport->handler)($payload);

    expect($transport->sent)->toHaveCount(1);
    $response = json_decode((string)$transport->sent[0], true);

    expect($response)->toEqual([
        'jsonrpc' => '2.0',
        'id' => 999,
        'error' => [
            'code' => -32603,
            'message' => 'Something went wrong while processing the request.',
        ],
    ]);
});

it('rejects wrongly typed params as invalid params', function (): void {
    config(['debug' => true]);

    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    ($transport->handler)(json_encode([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => ['x'], '_meta' => protocolMeta()],
    ]));

    expect(json_decode((string)$transport->sent[0], true))->toBe([
        'jsonrpc' => '2.0',
        'id' => 1,
        'error' => [
            'code' => -32602,
            'message' => 'The name field must be a string.',
        ],
    ]);
});

it('rejects a request body that is not a json object', function (string $body): void {
    config(['debug' => true]);

    $transport = new ArrayTransport();
    $server = new ExampleServer($transport);

    $server->start();

    ($transport->handler)($body);

    expect(json_decode((string)$transport->sent[0], true))->toBe([
        'jsonrpc' => '2.0',
        'error' => [
            'code' => -32600,
            'message' => 'Invalid Request: The request must be a JSON object.',
        ],
    ]);
})->with(['null', '1', '"string"', 'true', '[1]', '[{"jsonrpc":"2.0","id":1,"method":"ping"}]']);

it('responds with an internal error when the result cannot be encoded', function (bool $debug, mixed $value, string $message): void {
    config(['debug' => $debug]);

    $transport = new ArrayTransport();
    $server = new class ($transport) extends Server
    {
        protected array $methods = [
            'test/method' => CustomMethodHandler::class,
        ];
    };

    $this->instance(CustomMethodHandler::class, new class ($value) implements Method
    {
        public function __construct(private mixed $value)
        {
        }

        public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
        {
            return JsonRpcResponse::result($request->id, ['value' => $this->value]);
        }
    });

    $server->start();

    ($transport->handler)(json_encode([
        'jsonrpc' => '2.0',
        'id' => 999,
        'method' => 'test/method',
        'params' => ['_meta' => protocolMeta()],
    ]));

    expect(json_decode((string)$transport->sent[0], true))->toBe([
        'jsonrpc' => '2.0',
        'id' => 999,
        'error' => [
            'code' => -32603,
            'message' => $message,
        ],
    ]);
})->with([
    'invalid utf-8' => [false, "caf\xe9", 'Something went wrong while processing the request.'],
    'nan' => [false, NAN, 'Something went wrong while processing the request.'],
    'invalid utf-8 in debug' => [true, "caf\xe9", 'Malformed UTF-8 characters, possibly incorrectly encoded'],
]);

it('drops a streamed notification that cannot be encoded and still sends the result', function (): void {
    $transport = new ArrayTransport();
    $server = new class ($transport) extends Server
    {
        protected array $methods = [
            'test/method' => CustomMethodHandler::class,
        ];
    };

    $this->instance(CustomMethodHandler::class, new class implements Method
    {
        public function handle(JsonRpcRequest $request, ServerContext $context): iterable
        {
            yield JsonRpcResponse::notification('notifications/progress', ['progress' => NAN]);
            yield JsonRpcResponse::result($request->id, ['value' => 'ok']);
        }
    });

    $server->start();

    ($transport->handler)(json_encode([
        'jsonrpc' => '2.0',
        'id' => 999,
        'method' => 'test/method',
        'params' => ['_meta' => protocolMeta()],
    ]));

    expect($transport->sent)->toHaveCount(1);

    $response = json_decode((string)$transport->sent[0], true);

    expect($response['id'])->toBe(999)
        ->and($response['result']['value'])->toBe('ok');
});

it('forwards icons() into the server context', function (): void {
    $server = new class (new ArrayTransport()) extends Server
    {
        protected function icons(): array
        {
            return [new Icon('https://example.com/server.png', mimeType: 'image/png')];
        }
    };

    $context = $server->createContext();

    expect($context->implementation->icons)->toHaveCount(1)
        ->and($context->implementation->icons[0])->toBeInstanceOf(Icon::class)
        ->and($context->implementation->icons[0]->src)->toBe('https://example.com/server.png');
});

it('reads class-level Icon attributes into the server context', function (): void {
    $server = new IconAttributeServer(new ArrayTransport());

    $context = $server->createContext();

    expect($context->implementation->icons)->toHaveCount(2)
        ->and($context->implementation->icons[0]->src)->toBe('https://example.com/icon.png')
        ->and($context->implementation->icons[0]->mimeType)->toBe('image/png')
        ->and($context->implementation->icons[0]->sizes)->toBe(['48x48'])
        ->and($context->implementation->icons[1]->src)->toBe('https://example.com/icon-dark.svg')
        ->and($context->implementation->icons[1]->theme)->toBe(IconTheme::Dark);
});

it('merges Icon attributes with icons() method output', function (): void {
    $server = new MixedIconServer(new ArrayTransport());

    $context = $server->createContext();

    expect($context->implementation->icons)->toHaveCount(2)
        ->and($context->implementation->icons[0]->src)->toBe('https://example.com/from-attribute.png')
        ->and($context->implementation->icons[1]->src)->toBe('https://example.com/from-method.png');
});

#[IconAttribute('https://example.com/icon.png', mimeType: 'image/png', sizes: ['48x48'])]
#[IconAttribute('https://example.com/icon-dark.svg', theme: IconTheme::Dark)]
class IconAttributeServer extends Server
{
}

#[IconAttribute('https://example.com/from-attribute.png')]
class MixedIconServer extends Server
{
    #[\Override]
    protected function icons(): array
    {
        return [new Icon('https://example.com/from-method.png')];
    }
}

class OpinionatedMethodHandler implements Method
{
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        return JsonRpcResponse::result($request->id, [
            'resultType' => 'input_required',
            '_meta' => ['app/trace' => 'abc'],
        ]);
    }
}
