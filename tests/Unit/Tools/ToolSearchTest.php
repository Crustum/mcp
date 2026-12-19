<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\JsonSchema\Contracts\JsonSchema;
use Crustum\Mcp\Enums\MetaKey;
use Crustum\Mcp\Request;
use Crustum\Mcp\Response;
use Crustum\Mcp\ResponseFactory;
use Crustum\Mcp\Schema\Implementation;
use Crustum\Mcp\Server;
use Crustum\Mcp\Server\Conformance\Tools\ProgressTool;
use Crustum\Mcp\Server\Methods\CallTool;
use Crustum\Mcp\Server\ServerContext;
use Crustum\Mcp\Server\Tool;
use Crustum\Mcp\Server\Tools\Annotations\IsDestructive;
use Crustum\Mcp\Server\Tools\ExecuteTools;
use Crustum\Mcp\Server\Tools\SearchTools;
use Crustum\Mcp\Server\Tools\ToolSearch;
use Crustum\Mcp\Server\Transport\FakeTransporter;
use Crustum\Mcp\Support\ContainerRegistry;
use Crustum\Mcp\Support\McpContainerBindings;
use Crustum\Mcp\Transport\JsonRpcRequest;
use Crustum\Mcp\Transport\JsonRpcResponse;
use Crustum\Mcp\Test\Fixtures\SayHiTool;
use Crustum\Mcp\Test\Fixtures\StreamingTool;
use Crustum\Mcp\Test\Fixtures\StructuredContentTool;

/**
 * Build a server context with a ToolSearch catalog.
 *
 * @param array<int, \Crustum\Mcp\Server\Tool|string> $tools Catalog tools
 * @return \Crustum\Mcp\Server\ServerContext
 */
function toolSearchContext(array $tools): ServerContext
{
    return new ServerContext(
        supportedProtocolVersions: ['2025-03-26'],
        serverCapabilities: [],
        implementation: new Implementation('Test Server', '1.0.0'),
        instructions: 'Test instructions',
        maxPaginationLength: 50,
        defaultPaginationLength: 10,
        tools: [ToolSearch::class => $tools],
        resources: [],
        prompts: [],
    );
}

/**
 * Find a tool by name in a server context.
 *
 * @param \Crustum\Mcp\Server\ServerContext $context Server context
 * @param string $name Tool name
 * @return \Crustum\Mcp\Server\Tool
 */
function toolFromContext(ServerContext $context, string $name): Tool
{
    $tool = $context->tools()->filter(fn(Tool $tool): bool => $tool->name() === $name)->first();

    if (!$tool instanceof Tool) {
        throw new \LogicException("Tool [{$name}] was not registered.");
    }

    return $tool;
}

/**
 * Call a tool through the tools/call method and return the final result.
 *
 * @param \Crustum\Mcp\Server\ServerContext $context Server context
 * @param \Crustum\Mcp\Server\Tool $tool Tool instance
 * @param array<string, mixed> $arguments Tool arguments
 * @return array<string, mixed>
 */
function callContextTool(ServerContext $context, Tool $tool, array $arguments = []): array
{
    $responses = callContextToolResponses($context, $tool, $arguments);
    $result = $responses[array_key_last($responses)]['result'];

    if (isset($result['content'][0]['text'])) {
        $payload = json_decode($result['content'][0]['text'], true);

        if (is_array($payload)) {
            $result['payload'] = $payload;
        }
    }

    return $result;
}

/**
 * Call a tool through the tools/call method and return every response frame.
 *
 * @param \Crustum\Mcp\Server\ServerContext $context Server context
 * @param \Crustum\Mcp\Server\Tool $tool Tool instance
 * @param array<string, mixed> $arguments Tool arguments
 * @return array<int, array<string, mixed>>
 */
function callContextToolResponses(ServerContext $context, Tool $tool, array $arguments = []): array
{
    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => $tool->name(),
            'arguments' => $arguments,
        ],
    ]);

    $response = (new CallTool())->handle($request, $context);
    $responses = $response instanceof JsonRpcResponse ? [$response] : iterator_to_array($response);

    return array_map(fn(JsonRpcResponse $response): array => $response->toArray(), $responses);
}

it('supports declaring a searchable tool group on the server', function (): void {
    $server = new class(new FakeTransporter()) extends Server
    {
        public array $tools = [
            StructuredContentTool::class,
            ToolSearch::class => [
                SayHiTool::class,
            ],
        ];
    };

    $context = $server->createContext();
    $tools = $context->tools();
    $searchTools = $tools->filter(fn(Tool $tool): bool => $tool->name() === 'search_tools')->first();

    expect(array_map(fn(Tool $tool): string => $tool->name(), $tools->toList()))->toBe([
        'structured-content-tool',
        'search_tools',
        'execute_tools',
    ])->and($searchTools)->toBeInstanceOf(SearchTools::class);

    if (!$searchTools instanceof Tool) {
        throw new \LogicException('The search tool was not registered.');
    }

    $result = callContextTool($context, $searchTools, ['query' => 'person name']);

    expect($result['payload']['tools'][0]['name'])->toBe('say-hi-tool');
});

it('searches hidden tools and returns their complete schemas', function (): void {
    $context = toolSearchContext([
        SayHiTool::class,
        StructuredContentTool::class,
    ]);
    $searchTools = toolFromContext($context, 'search_tools');

    $result = callContextTool($context, $searchTools, [
        'query' => 'person name',
    ]);

    expect($searchTools)->toBeInstanceOf(SearchTools::class)
        ->and($searchTools->name())->toBe('search_tools')
        ->and($result['isError'])->toBeFalse()
        ->and($result['payload'])->toEqual([
            'ok' => true,
            'tools' => [[
                'name' => 'say-hi-tool',
                'description' => 'This tool says hello to a person',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => [
                            'type' => 'string',
                            'description' => 'The name of the person to greet',
                        ],
                    ],
                    'required' => ['name'],
                ],
            ]],
            'hasMore' => false,
        ]);
});

it('includes tool annotations in search results', function (): void {
    $annotatedTool = new #[IsDestructive] class extends Tool
    {
        protected string $name = 'delete-thing-tool';

        protected string $description = 'Deletes a thing';

        public function handle(): Response
        {
            return Response::text('deleted');
        }
    };

    $context = toolSearchContext([$annotatedTool]);
    $searchTools = toolFromContext($context, 'search_tools');

    $result = callContextTool($context, $searchTools, ['query' => 'delete']);

    expect($result['payload']['tools'][0]['annotations'])->toBe(['destructiveHint' => true]);
});

it('executes multiple independent tools synchronously', function (): void {
    $context = toolSearchContext([
        SayHiTool::class,
        StructuredContentTool::class,
    ]);
    $executeTools = toolFromContext($context, 'execute_tools');

    $result = callContextTool($context, $executeTools, [
        'calls' => [
            ['name' => 'say-hi-tool', 'arguments' => ['name' => 'Taylor']],
            ['name' => 'structured-content-tool', 'arguments' => []],
        ],
    ]);

    expect($executeTools)->toBeInstanceOf(ExecuteTools::class)
        ->and($executeTools->name())->toBe('execute_tools')
        ->and($result['isError'])->toBeFalse()
        ->and($result['payload'])->toBe([
            'ok' => true,
            'results' => [
                [
                    'name' => 'say-hi-tool',
                    'content' => [['type' => 'text', 'text' => 'Hello, Taylor!']],
                    'isError' => false,
                ],
                [
                    'name' => 'structured-content-tool',
                    'content' => [],
                    'isError' => false,
                    'structuredContent' => [
                        'temperature' => 22.5,
                        'conditions' => 'Partly cloudy',
                        'humidity' => 65,
                    ],
                ],
            ],
        ]);
});

it('keeps the text a tool returns alongside its structured content', function (): void {
    $summaryTool = new class extends Tool
    {
        protected string $name = 'summary-tool';

        public function handle(): ResponseFactory
        {
            return Response::make(Response::text('Found 2 results'))->withStructuredContent(['count' => 2]);
        }
    };

    $context = toolSearchContext([$summaryTool]);
    $executeTools = toolFromContext($context, 'execute_tools');

    $result = callContextTool($context, $executeTools, [
        'calls' => [['name' => 'summary-tool', 'arguments' => []]],
    ]);

    expect($result['payload']['results'])->toBe([[
        'name' => 'summary-tool',
        'content' => [['type' => 'text', 'text' => 'Found 2 results']],
        'isError' => false,
        'structuredContent' => ['count' => 2],
    ]]);
});

it('counts structured content once against the output limit', function (): void {
    Configure::write('Mcp.tool_search.max_output_bytes', 256);

    try {
        $structuredTool = new class extends Tool
        {
            protected string $name = 'structured-tool';

            public function handle(): ResponseFactory
            {
                return Response::structured(['value' => str_repeat('x', 120)]);
            }
        };

        $context = toolSearchContext([$structuredTool]);
        $executeTools = toolFromContext($context, 'execute_tools');

        $result = callContextTool($context, $executeTools, [
            'calls' => [['name' => 'structured-tool', 'arguments' => []]],
        ]);

        expect($result['isError'])->toBeFalse()
            ->and($result['payload'])->toBe([
                'ok' => true,
                'results' => [[
                    'name' => 'structured-tool',
                    'content' => [],
                    'isError' => false,
                    'structuredContent' => ['value' => str_repeat('x', 120)],
                ]],
            ]);
    } finally {
        Configure::delete('Mcp.tool_search.max_output_bytes');
    }
});

it('answers a hidden tool the same way as an unknown one', function (): void {
    $hiddenTool = new class extends Tool
    {
        protected string $name = 'hidden_tool';

        public function shouldRegister(): bool
        {
            return false;
        }

        public function handle(Request $request): Response
        {
            return Response::text('secret');
        }
    };

    $context = toolSearchContext([$hiddenTool]);
    $executeTools = toolFromContext($context, 'execute_tools');

    $text = fn(string $name): string => callContextTool($context, $executeTools, [
        'calls' => [['name' => $name, 'arguments' => []]],
    ])['payload']['results'][0]['content'][0]['text'];

    expect($text('hidden_tool'))->toBe('Tool [hidden_tool] was not found in the catalog.')
        ->and($text('no_such_tool'))->toBe('Tool [no_such_tool] was not found in the catalog.');
});

it('drops the structured content text from streamed tool results', function (): void {
    $streamedTool = new class extends Tool
    {
        protected string $name = 'streamed-structured-tool';

        public function handle(): Generator
        {
            yield Response::notification('progress', ['step' => 1]);

            yield Response::structured(['count' => 2]);
        }
    };

    $context = toolSearchContext([$streamedTool]);
    $executeTools = toolFromContext($context, 'execute_tools');

    $result = callContextTool($context, $executeTools, [
        'calls' => [['name' => 'streamed-structured-tool', 'arguments' => []]],
    ]);

    expect($result['payload']['results'])->toBe([[
        'name' => 'streamed-structured-tool',
        'content' => [],
        'isError' => false,
        'structuredContent' => ['count' => 2],
    ]]);
});

it('does not forward nested progress notifications', function (): void {
    $context = toolSearchContext([ProgressTool::class]);
    $executeTools = toolFromContext($context, 'execute_tools');
    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => $executeTools->name(),
            'arguments' => ['calls' => [
                ['name' => 'test_tool_with_progress'],
                ['name' => 'test_tool_with_progress'],
            ]],
            '_meta' => ['progressToken' => 'abc'],
        ],
    ]);

    $this->instance('mcp.request', $request->toRequest());

    $responses = array_map(
        fn(JsonRpcResponse $response): array => $response->toArray(),
        iterator_to_array((new CallTool())->handle($request, $context)),
    );

    expect($responses)->toHaveCount(1)
        ->and(json_decode($responses[0]['result']['content'][0]['text'], true)['ok'])->toBeTrue();
});

it('stops executing after the first tool error', function (): void {
    $calls = [];

    $recordingTool = new class($calls) extends Tool
    {
        public function __construct(private array &$calls)
        {
        }

        public function handle(Request $request): Response
        {
            $this->calls[] = $request->get('value');

            return Response::text((string)$request->get('value'));
        }

        public function schema(JsonSchema $schema): array
        {
            return ['value' => $schema->string()->required()];
        }
    };

    $context = toolSearchContext([
        SayHiTool::class,
        $recordingTool,
    ]);
    $executeTools = toolFromContext($context, 'execute_tools');

    $result = callContextTool($context, $executeTools, [
        'calls' => [
            ['name' => 'say-hi-tool', 'arguments' => []],
            ['name' => $recordingTool->name(), 'arguments' => ['value' => 'not-run']],
        ],
    ]);

    expect($result['isError'])->toBeTrue()
        ->and($result['payload']['ok'])->toBeFalse()
        ->and($result['payload']['results'])->toHaveCount(1)
        ->and($result['payload']['results'][0]['isError'])->toBeTrue()
        ->and($calls)->toBe([]);
});

it('forwards nested tool notifications', function (): void {
    $context = toolSearchContext([StreamingTool::class]);
    $executeTools = toolFromContext($context, 'execute_tools');
    $responses = callContextToolResponses($context, $executeTools, [
        'calls' => [[
            'name' => 'streaming-tool',
            'arguments' => ['count' => 2],
        ]],
    ]);

    expect($responses)->toHaveCount(3)
        ->and($responses[0]['method'])->toBe('stream/progress')
        ->and($responses[1]['method'])->toBe('stream/progress')
        ->and(json_decode($responses[2]['result']['content'][0]['text'], true)['ok'])->toBeTrue();
});

it('enforces the configured call and output limits', function (): void {
    Configure::write('Mcp.tool_search.max_tool_calls', 1);
    Configure::write('Mcp.tool_search.max_output_bytes', 256);

    try {
        $context = toolSearchContext([SayHiTool::class]);
        $executeTools = toolFromContext($context, 'execute_tools');

        $callLimit = callContextTool($context, $executeTools, [
            'calls' => [
                ['name' => 'say-hi-tool', 'arguments' => ['name' => 'One']],
                ['name' => 'say-hi-tool', 'arguments' => ['name' => 'Two']],
            ],
        ]);

        $outputLimit = callContextTool($context, $executeTools, [
            'calls' => [[
                'name' => 'say-hi-tool',
                'arguments' => ['name' => str_repeat('x', 256)],
            ]],
        ]);

        expect($callLimit['isError'])->toBeTrue()
            ->and($callLimit['content'][0]['text'])->toContain('The calls field must not have more than 1 items.')
            ->and($outputLimit['payload'])->toBe([
                'ok' => false,
                'error' => [
                    'kind' => 'OutputLimitExceeded',
                    'message' => 'The tool output exceeded 256 bytes.',
                ],
                'completedToolCalls' => 1,
                'attemptedToolCalls' => 1,
            ]);
    } finally {
        Configure::delete('Mcp.tool_search.max_tool_calls');
        Configure::delete('Mcp.tool_search.max_output_bytes');
    }
});

it('expands into two tools and rejects duplicate catalog names', function (): void {
    $context = toolSearchContext([
        SayHiTool::class,
        new SayHiTool(),
    ]);
    $searchTools = toolFromContext($context, 'search_tools');
    $executeTools = toolFromContext($context, 'execute_tools');

    $result = callContextTool($context, $searchTools);

    expect([$searchTools->name(), $executeTools->name()])->toBe(['search_tools', 'execute_tools'])
        ->and($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toBe('Duplicate tool name [say-hi-tool] in ToolSearch catalog.');
});

it('rejects generated tool name collisions', function (): void {
    $context = new ServerContext(
        supportedProtocolVersions: ['2025-03-26'],
        serverCapabilities: [],
        implementation: new Implementation('Test Server', '1.0.0'),
        instructions: 'Test instructions',
        maxPaginationLength: 50,
        defaultPaginationLength: 10,
        tools: [
            ToolSearch::class => [SayHiTool::class],
            new class extends Tool
            {
                protected string $name = 'search_tools';

                public function handle(): Response
                {
                    return Response::text('collision');
                }
            },
        ],
        resources: [],
        prompts: [],
    );

    expect(fn(): mixed => $context->tools())
        ->toThrow(\InvalidArgumentException::class, 'Duplicate server tool name [search_tools].');
});

class ElicitingCatalogTool extends Tool
{
    protected string $name = 'eliciting-catalog-tool';

    protected string $description = 'Asks the user for their name';

    public function handle(Request $request): Response
    {
        $response = $request->ask('Your name', fn (JsonSchema $schema): array => [
            'name' => $schema->string()->required(),
        ]);

        return Response::text("Hi {$response['name']}");
    }
}

class StreamingElicitingCatalogTool extends Tool
{
    protected string $name = 'streaming-eliciting-catalog-tool';

    protected string $description = 'Asks the user for their name while streaming';

    public function handle(Request $request): Generator
    {
        $response = $request->ask('Your name', fn (JsonSchema $schema): array => [
            'name' => $schema->string()->required(),
        ]);

        yield Response::text("Hi {$response['name']}");
    }
}

it('fails catalog tools that request user input', function (string $name, array $capabilities): void {
    $context = toolSearchContext([ElicitingCatalogTool::class, StreamingElicitingCatalogTool::class]);
    $executeTools = toolFromContext($context, 'execute_tools');

    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => $executeTools->name(),
            'arguments' => ['calls' => [['name' => $name, 'arguments' => []]]],
            '_meta' => [MetaKey::CLIENT_CAPABILITIES->value => $capabilities],
        ],
    ]);

    McpContainerBindings::bindRequest(ContainerRegistry::getInstance(), $request->toRequest());

    try {
        $response = (new CallTool())->handle($request, $context);
        $response = $response instanceof JsonRpcResponse ? $response : array_values(iterator_to_array($response))[0];
    } finally {
        McpContainerBindings::releaseRequest(ContainerRegistry::getInstance());
    }

    $result = $response->toArray()['result'];

    expect($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toContain("Tool [{$name}] requested user input, which is not supported through tool search.");
})->with(['eliciting-catalog-tool', 'streaming-eliciting-catalog-tool'])->with([
    'with elicitation' => [['elicitation' => ['form' => []]]],
    'without elicitation' => [[]],
]);

class FallbackCatalogTool extends Tool
{
    protected string $name = 'fallback-catalog-tool';

    protected string $description = 'Asks the user for their name when it can';

    public function handle(Request $request): Response
    {
        if (!$request->canAsk()) {
            return Response::text('Hi stranger');
        }

        $response = $request->ask('Your name', fn (JsonSchema $schema): array => [
            'name' => $schema->string()->required(),
        ]);

        return Response::text("Hi {$response['name']}");
    }
}

function executeCatalogTool(string $name): mixed
{
    $context = toolSearchContext([FallbackCatalogTool::class]);
    $executeTools = toolFromContext($context, 'execute_tools');

    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => $executeTools->name(),
            'arguments' => ['calls' => [['name' => $name, 'arguments' => []]]],
            '_meta' => [MetaKey::CLIENT_CAPABILITIES->value => ['elicitation' => ['form' => []]]],
        ],
    ]);

    McpContainerBindings::bindRequest(ContainerRegistry::getInstance(), $request->toRequest());

    try {
        $response = (new CallTool())->handle($request, $context);
        $response = $response instanceof JsonRpcResponse ? $response : array_values(iterator_to_array($response))[0];
    } finally {
        McpContainerBindings::releaseRequest(ContainerRegistry::getInstance());
    }

    return $response->toArray()['result'];
}

it('tells catalog tools they cannot ask so they fall back', function (): void {
    $result = executeCatalogTool('fallback-catalog-tool');

    expect(json_encode($result))->toContain('Hi stranger')
        ->not->toContain('requested user input');
});
