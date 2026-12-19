<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Mcp\Exception\JsonRpcException;
use Crustum\Mcp\Request;
use Crustum\Mcp\Schema\Implementation;
use Crustum\Mcp\Server\Authorization\AllowAllToolAuthorizer;
use Crustum\Mcp\Server\Authorization\ToolGate;
use Crustum\Mcp\Server\Methods\CallTool;
use Crustum\Mcp\Server\Methods\ListTools;
use Crustum\Mcp\Server\ServerContext;
use Crustum\Mcp\Server\Tools\ToolSearch;
use Crustum\Mcp\Support\ContainerRegistry;
use Crustum\Mcp\Support\McpContainerBindings;
use Crustum\Mcp\Test\Fixtures\AllowListAuthorizer;
use Crustum\Mcp\Test\Fixtures\ArrayTransport;
use Crustum\Mcp\Test\Fixtures\CurrentTimeTool;
use Crustum\Mcp\Test\Fixtures\GatedServer;
use Crustum\Mcp\Test\Fixtures\IdentityEchoTool;
use Crustum\Mcp\Test\Fixtures\SayHiTool;
use Crustum\Mcp\Transport\JsonRpcRequest;
use Crustum\Mcp\Transport\JsonRpcResponse;

/**
 * Bind an MCP request identity for gate resolution in direct handler tests.
 *
 * @param mixed $identity Identity to expose to the gate
 * @return void
 */
function bindGateIdentity(mixed $identity): void
{
    $request = new Request([]);
    $request->setIdentity($identity);
    McpContainerBindings::bindRequest(ContainerRegistry::getInstance(), $request);
}

/**
 * Build a server context with a tool gate.
 *
 * @param array<int, class-string<\Crustum\Mcp\Server\Tool>> $tools Registered tools
 * @param \Crustum\Mcp\Server\Authorization\ToolAuthorizerInterface|null $authorizer Authorizer
 * @return \Crustum\Mcp\Server\ServerContext
 */
function gatedContext(array $tools, ?object $authorizer = null): ServerContext
{
    return new ServerContext(
        supportedProtocolVersions: ['2025-03-26'],
        serverCapabilities: [],
        implementation: new Implementation('test', '1.0.0'),
        instructions: 'test',
        maxPaginationLength: 50,
        defaultPaginationLength: 5,
        tools: $tools,
        resources: [],
        prompts: [],
        authorizer: $authorizer ?? new AllowListAuthorizer(['say-hi-tool']),
    );
}

beforeEach(function (): void {
    Configure::delete('Mcp.authorization.authorizer');
    Configure::delete('Mcp.authorization.trusted');
    bindGateIdentity('user-1');
});

afterEach(function (): void {
    Configure::delete('Mcp.authorization.authorizer');
    Configure::delete('Mcp.authorization.trusted');
    McpContainerBindings::releaseRequest(ContainerRegistry::getInstance());
});

it('filters denied tools from the list before pagination', function (): void {
    $context = gatedContext([SayHiTool::class, CurrentTimeTool::class]);

    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/list',
        'params' => [],
    ]);
    $response = (new ListTools())->handle($request, $context);

    expect($response)->toBeInstanceOf(JsonRpcResponse::class);
    $names = array_column($response->toArray()['result']['tools'], 'name');

    expect($names)->toBe(['say-hi-tool']);
});

it('lists every tool with the default authorizer', function (): void {
    $context = gatedContext([SayHiTool::class, CurrentTimeTool::class], new AllowAllToolAuthorizer());

    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/list',
        'params' => [],
    ]);
    $response = (new ListTools())->handle($request, $context);
    $names = array_column($response->toArray()['result']['tools'], 'name');

    expect($names)->toBe(['say-hi-tool', 'current-time-tool']);
});

it('answers denied calls exactly like unknown tools', function (): void {
    $context = gatedContext([SayHiTool::class, CurrentTimeTool::class]);

    $denied = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'current-time-tool', 'arguments' => []],
    ]);

    try {
        (new CallTool())->handle($denied, $context);
        expect(false)->toBeTrue('Denied call did not throw.');
    } catch (JsonRpcException $jsonRpcException) {
        expect($jsonRpcException->getCode())->toBe(-32602)
            ->and($jsonRpcException->getMessage())->toBe('Tool [current-time-tool] not found.');
    }

    $missing = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/call',
        'params' => ['name' => 'no-such-tool', 'arguments' => []],
    ]);

    try {
        (new CallTool())->handle($missing, $context);
        expect(false)->toBeTrue('Missing call did not throw.');
    } catch (JsonRpcException $jsonRpcException) {
        expect($jsonRpcException->getCode())->toBe(-32602)
            ->and($jsonRpcException->getMessage())->toBe('Tool [no-such-tool] not found.');
    }
});

it('calls allowed tools normally', function (): void {
    $context = gatedContext([SayHiTool::class, CurrentTimeTool::class]);

    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'say-hi-tool', 'arguments' => ['name' => 'Bob']],
    ]);
    $response = (new CallTool())->handle($request, $context);

    expect($response)->toBeInstanceOf(JsonRpcResponse::class);
    expect(json_encode($response->toArray()))->toContain('Hello, Bob!');
});

it('keeps registration eligibility separate from the gate', function (): void {
    $context = gatedContext([SayHiTool::class], new AllowAllToolAuthorizer());

    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/list',
        'params' => [],
    ]);
    $names = array_column((new ListTools())->handle($request, $context)->toArray()['result']['tools'], 'name');

    expect($names)->toBe(['say-hi-tool']);
});

it('prefers the server authorizer over shared config', function (): void {
    Configure::write('Mcp.authorization.authorizer', new AllowListAuthorizer([]));

    $server = new GatedServer(new ArrayTransport());
    $authorizer = $server->createContext()->authorizer;

    expect($authorizer)->toBeInstanceOf(AllowListAuthorizer::class);
});

it('falls back to shared config without a server authorizer', function (): void {
    $configured = new AllowListAuthorizer(['say-hi-tool']);
    Configure::write('Mcp.authorization.authorizer', $configured);

    expect(ToolGate::resolveAuthorizer(null))->toBe($configured);
});

it('trusts every tool when explicitly configured', function (): void {
    Configure::write('Mcp.authorization.trusted', true);

    $server = new GatedServer(new ArrayTransport());

    expect($server->createContext()->trusted)->toBeTrue();
});

it('hides denied catalog tools from search', function (): void {
    $catalog = new ToolSearch([SayHiTool::class, CurrentTimeTool::class]);
    $catalog->setAuthorization(new AllowListAuthorizer(['say-hi-tool']), false);

    $result = $catalog->search('', 10, 'user-1');
    $names = array_column($result['tools'], 'name');

    expect($names)->toBe(['say-hi-tool']);
});

it('answers denied catalog calls like unknown names', function (): void {
    $catalog = new ToolSearch([SayHiTool::class, CurrentTimeTool::class]);
    $catalog->setAuthorization(new AllowListAuthorizer(['say-hi-tool']), false);

    $parent = new Request([]);
    $parent->setIdentity('user-1');
    
    $responses = $catalog->execute([['name' => 'current-time-tool', 'arguments' => []]], $parent);
    $last = $responses[array_key_last($responses)];
    $payload = json_decode((string)$last->content(), true);

    expect($payload['results'][0]['isError'])->toBeTrue()
        ->and($payload['results'][0]['content'][0]['text'])->toContain('was not found in the catalog');
});

it('runs catalog tools with the parent identity', function (): void {
    $catalog = new ToolSearch([IdentityEchoTool::class]);
    $catalog->setAuthorization(new AllowListAuthorizer(['identity-echo']), false);

    $parent = new Request([]);
    $parent->setIdentity('user-9');
    
    $responses = $catalog->execute([['name' => 'identity-echo', 'arguments' => []]], $parent);
    $last = $responses[array_key_last($responses)];
    $payload = json_decode((string)$last->content(), true);

    expect($payload['results'][0]['content'][0]['text'])->toContain('user-9');
});

it('authorizes full server dispatches per tool', function (): void {
    GatedServer::actingAs('user-1')->tool(SayHiTool::class, ['name' => 'Bob'])
        ->assertOk()
        ->assertSee('Hello, Bob!');

    GatedServer::actingAs('user-1')->tool(CurrentTimeTool::class)
        ->assertHasErrors();

    GatedServer::actingAs('user-1')->tools()
        ->assertRegistered(SayHiTool::class)
        ->assertNotRegistered(CurrentTimeTool::class);
});

it('trusts stdio-flagged servers without identity', function (): void {
    Configure::write('Mcp.authorization.trusted', true);

    GatedServer::tool(CurrentTimeTool::class)
        ->assertHasNoErrors();
});
