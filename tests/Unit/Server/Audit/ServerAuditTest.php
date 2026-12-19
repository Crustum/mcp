<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Mcp\Exception\JsonRpcException;
use Crustum\Mcp\Request;
use Crustum\Mcp\Response;
use Crustum\Mcp\Schema\Implementation;
use Crustum\Mcp\Server\Audit\AuditSettings;
use Crustum\Mcp\Server\Authorization\AllowAllToolAuthorizer;
use Crustum\Mcp\Server\Methods\CallTool;
use Crustum\Mcp\Server\Methods\GetPrompt;
use Crustum\Mcp\Server\Methods\ReadResource;
use Crustum\Mcp\Server\ServerContext;
use Crustum\Mcp\Server\Tool;
use Crustum\Mcp\Server\Tools\ToolSearch;
use Crustum\Mcp\Support\ContainerRegistry;
use Crustum\Mcp\Support\McpContainerBindings;
use Crustum\Mcp\Test\Fixtures\AllowListAuthorizer;
use Crustum\Mcp\Test\Fixtures\AuditedServer;
use Crustum\Mcp\Test\Fixtures\CurrentTimeTool;
use Crustum\Mcp\Test\Fixtures\DailyPlanResource;
use Crustum\Mcp\Test\Fixtures\GatedAuditedServer;
use Crustum\Mcp\Test\Fixtures\QuietTool;
use Crustum\Mcp\Test\Fixtures\SayHiTool;
use Crustum\Mcp\Test\Fixtures\SecretTool;
use Crustum\Mcp\Test\Fixtures\TellMeHiPrompt;
use Crustum\Mcp\Transport\JsonRpcRequest;
use Crustum\Mcp\Transport\JsonRpcResponse;

/**
 * Bind an MCP request identity for handler-level audit tests.
 *
 * @param mixed $identity Identity to expose to the audit recorder
 * @return void
 */
function bindAuditIdentity(mixed $identity): void
{
    $request = new Request([]);
    $request->setIdentity($identity);
    McpContainerBindings::bindRequest(ContainerRegistry::getInstance(), $request);
}

/**
 * Build an audited server context for method handler tests.
 *
 * @param array<int, class-string|string|\Crustum\Mcp\Server\Tool> $tools Registered tools
 * @param \Crustum\Mcp\Server\Audit\AuditSettings|null $audit Audit settings
 * @param \Crustum\Mcp\Server\Authorization\ToolAuthorizerInterface|null $authorizer Authorizer
 * @return \Crustum\Mcp\Server\ServerContext
 */
function auditedContext(array $tools, ?AuditSettings $audit, ?object $authorizer = null): ServerContext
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
        authorizer: $authorizer ?? new AllowAllToolAuthorizer(),
        trusted: false,
        audit: $audit,
    );
}

beforeEach(function (): void {
    foreach (['log', 'arguments', 'redact', 'maxLength'] as $key) {
        Configure::delete("Mcp.audit.{$key}");
    }

    bindAuditIdentity('user-1');
});

afterEach(function (): void {
    foreach (['log', 'arguments', 'redact', 'maxLength'] as $key) {
        Configure::delete("Mcp.audit.{$key}");
    }

    McpContainerBindings::releaseRequest(ContainerRegistry::getInstance());
});

it('records successful tool calls through full dispatch', function (): void {
    $records = [];
    $listener = collectAuditEvents($records);

    try {
        AuditedServer::actingAs('user-1')->tool(SayHiTool::class, ['name' => 'Bob'])->assertOk();
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1);
    expect($records[0])->toMatchArray([
        'direction' => 'in',
        'method' => 'tools/call',
        'name' => 'say-hi-tool',
        'outcome' => 'ok',
        'identity' => 'user-1',
        'arguments' => ['name' => 'Bob'],
        'error' => null,
    ])->and($records[0]['durationMs'])->toBeFloat()->toBeGreaterThanOrEqual(0.0);
});

it('records denied calls distinctly from unknown tools', function (): void {
    $records = [];
    $listener = collectAuditEvents($records);

    try {
        GatedAuditedServer::actingAs('user-1')->tool(CurrentTimeTool::class)->assertHasErrors();
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray([
            'outcome' => 'denied',
            'name' => 'current-time-tool',
            'identity' => 'user-1',
        ]);
});

it('records invalid calls for unknown tools', function (): void {
    $records = [];
    $listener = collectAuditEvents($records);

    $context = auditedContext(
        [SayHiTool::class],
        AuditSettings::resolve(new AuditSettings()),
    );
    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'no-such-tool'],
    ]);

    try {
        (new CallTool())->handle($request, $context);
        expect(false)->toBeTrue('Unknown tool did not throw.');
    } catch (JsonRpcException $jsonRpcException) {
        expect($jsonRpcException->getCode())->toBe(-32602);
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0]['outcome'])->toBe('invalid')
        ->and($records[0]['name'])->toBe('no-such-tool');
});

it('records tool errors with the first text', function (): void {
    $failing = new class extends Tool
    {
        protected string $name = 'failing-tool';

        public function handle(Request $request): Response
        {
            return Response::error('first problem');
        }
    };

    $records = [];
    $listener = collectAuditEvents($records);

    $context = auditedContext(
        [$failing],
        AuditSettings::resolve(new AuditSettings()),
    );
    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'failing-tool', 'arguments' => []],
    ]);

    try {
        $response = (new CallTool())->handle($request, $context);

        expect($response)->toBeInstanceOf(JsonRpcResponse::class);
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray(['outcome' => 'tool_error', 'error' => 'first problem']);
});

it('skips recording for tools with auditing disabled', function (): void {
    $records = [];
    $listener = collectAuditEvents($records);

    $context = auditedContext(
        [QuietTool::class, SayHiTool::class],
        AuditSettings::resolve(new AuditSettings()),
    );
    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'quiet-tool', 'arguments' => ['message' => 'hi']],
    ]);

    try {
        (new CallTool())->handle($request, $context);
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toBeEmpty();
});

it('merges per-tool redaction into the shared list', function (): void {
    Configure::write('Mcp.audit.redact', ['token']);

    $records = [];
    $listener = collectAuditEvents($records);

    $context = auditedContext(
        [SecretTool::class],
        AuditSettings::resolve(new AuditSettings()),
    );
    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'secret-tool', 'arguments' => ['login' => 'u', 'password' => 'p', 'token' => 't']],
    ]);

    try {
        (new CallTool())->handle($request, $context);
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records[0]['arguments'])->toBe(['login' => 'u', 'password' => '[redacted]', 'token' => '[redacted]']);
});

it('records prompt calls', function (): void {
    $records = [];
    $listener = collectAuditEvents($records);

    $context = new ServerContext(
        supportedProtocolVersions: ['2025-03-26'],
        serverCapabilities: [],
        implementation: new Implementation('test', '1.0.0'),
        instructions: 'test',
        maxPaginationLength: 50,
        defaultPaginationLength: 5,
        tools: [],
        resources: [],
        prompts: [TellMeHiPrompt::class],
        authorizer: new AllowAllToolAuthorizer(),
        trusted: false,
        audit: AuditSettings::resolve(new AuditSettings(methods: ['prompts/get'])),
    );
    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'prompts/get',
        'params' => ['name' => 'tell-me-hi-prompt'],
    ]);

    try {
        $response = (new GetPrompt())->handle($request, $context);

        expect($response)->toBeInstanceOf(JsonRpcResponse::class);
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray([
            'method' => 'prompts/get',
            'name' => 'tell-me-hi-prompt',
            'outcome' => 'ok',
        ]);
});

it('records invalid prompt names', function (): void {
    $records = [];
    $listener = collectAuditEvents($records);

    $context = new ServerContext(
        supportedProtocolVersions: ['2025-03-26'],
        serverCapabilities: [],
        implementation: new Implementation('test', '1.0.0'),
        instructions: 'test',
        maxPaginationLength: 50,
        defaultPaginationLength: 5,
        tools: [],
        resources: [],
        prompts: [],
        authorizer: new AllowAllToolAuthorizer(),
        trusted: false,
        audit: AuditSettings::resolve(new AuditSettings(methods: ['prompts/get'])),
    );
    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'prompts/get',
        'params' => ['name' => 'no-such-prompt'],
    ]);

    try {
        (new GetPrompt())->handle($request, $context);
        expect(false)->toBeTrue('Unknown prompt did not throw.');
    } catch (JsonRpcException $jsonRpcException) {
        expect($jsonRpcException->getCode())->toBe(-32602);
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray(['method' => 'prompts/get', 'outcome' => 'invalid']);
});

it('records resource reads', function (): void {
    $records = [];
    $listener = collectAuditEvents($records);

    $context = new ServerContext(
        supportedProtocolVersions: ['2025-03-26'],
        serverCapabilities: [],
        implementation: new Implementation('test', '1.0.0'),
        instructions: 'test',
        maxPaginationLength: 50,
        defaultPaginationLength: 5,
        tools: [],
        resources: [DailyPlanResource::class],
        prompts: [],
        authorizer: new AllowAllToolAuthorizer(),
        trusted: false,
        audit: AuditSettings::resolve(new AuditSettings(methods: ['resources/read'])),
    );
    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'resources/read',
        'params' => ['uri' => 'file://resources/daily-plan.md'],
    ]);

    try {
        $response = (new ReadResource())->handle($request, $context);

        expect($response)->toBeInstanceOf(JsonRpcResponse::class);
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray([
            'method' => 'resources/read',
            'name' => 'file://resources/daily-plan.md',
            'outcome' => 'ok',
        ]);
});

it('records invalid resource uris', function (): void {
    $records = [];
    $listener = collectAuditEvents($records);

    $context = new ServerContext(
        supportedProtocolVersions: ['2025-03-26'],
        serverCapabilities: [],
        implementation: new Implementation('test', '1.0.0'),
        instructions: 'test',
        maxPaginationLength: 50,
        defaultPaginationLength: 5,
        tools: [],
        resources: [],
        prompts: [],
        authorizer: new AllowAllToolAuthorizer(),
        trusted: false,
        audit: AuditSettings::resolve(new AuditSettings(methods: ['resources/read'])),
    );
    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'resources/read',
        'params' => ['uri' => 'file://missing'],
    ]);

    try {
        (new ReadResource())->handle($request, $context);
        expect(false)->toBeTrue('Unknown resource did not throw.');
    } catch (JsonRpcException $jsonRpcException) {
        expect($jsonRpcException->getCode())->toBe(-32602);
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray(['method' => 'resources/read', 'outcome' => 'invalid']);
});

it('skips methods outside the audited list', function (): void {
    $records = [];
    $listener = collectAuditEvents($records);

    try {
        AuditedServer::actingAs('user-1')->tools();
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toBeEmpty();
});

it('records catalog execution under the outer tool name', function (): void {
    $records = [];
    $listener = collectAuditEvents($records);

    $catalog = new ToolSearch([SayHiTool::class]);
    $catalog->setAuthorization(new AllowListAuthorizer(['say-hi-tool']), false);

    $context = auditedContext(
        [$catalog],
        AuditSettings::resolve(new AuditSettings()),
        new AllowListAuthorizer(['search_tools', 'execute_tools']),
    );
    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'execute_tools', 'arguments' => ['calls' => [['name' => 'say-hi-tool', 'arguments' => ['name' => 'Al']]]]],
    ]);

    try {
        $response = (new CallTool())->handle($request, $context);

        expect($response)->toBeInstanceOf(Generator::class);

        $frames = iterator_to_array($response);

        expect($frames)->not->toBeEmpty();
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray(['name' => 'execute_tools', 'outcome' => 'ok']);
});

it('records catalog execution as failed when an inner tool is denied', function (): void {
    $records = [];
    $listener = collectAuditEvents($records);

    $catalog = new ToolSearch([SayHiTool::class]);
    $catalog->setAuthorization(new AllowListAuthorizer(['search_tools']), false);

    $context = auditedContext(
        [$catalog],
        AuditSettings::resolve(new AuditSettings()),
        new AllowListAuthorizer(['execute_tools']),
    );
    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'execute_tools', 'arguments' => ['calls' => [['name' => 'say-hi-tool', 'arguments' => []]]]],
    ]);

    try {
        $response = (new CallTool())->handle($request, $context);

        expect($response)->toBeInstanceOf(Generator::class);

        iterator_to_array($response);
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray(['name' => 'execute_tools', 'outcome' => 'tool_error']);
});
