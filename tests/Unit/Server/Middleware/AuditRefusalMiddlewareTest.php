<?php
declare(strict_types=1);

use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Crustum\Mcp\Server\Audit\AuditRecorder;
use Crustum\Mcp\Server\Middleware\AuditRefusalMiddleware;
use Crustum\Mcp\Server\Registrar;
use Crustum\Mcp\Test\Fixtures\AuditedServer;
use Crustum\Mcp\Test\Fixtures\ExampleServer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Build a request carrying a JSON-RPC body and route params.
 *
 * @param array<string, mixed> $body Parsed request body
 * @param array<string, mixed> $params Route params
 * @return \Cake\Http\ServerRequest
 */
function auditRefusalRequest(array $body, array $params = []): ServerRequest
{
    return (new ServerRequest(['environment' => ['REQUEST_METHOD' => 'POST']]))
        ->withParsedBody($body)
        ->withAttribute('params', $params);
}

/**
 * Build a handler returning a fixed status.
 *
 * @param int $status HTTP status
 * @return \Psr\Http\Server\RequestHandlerInterface
 */
function auditRefusalHandler(int $status): RequestHandlerInterface
{
    return new class ($status) implements RequestHandlerInterface
    {
        public function __construct(private readonly int $status)
        {
        }

        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            return new Response(['status' => $this->status]);
        }
    };
}

beforeEach(function (): void {
    resetMcpRegistrarState();
    Registrar::getInstance()->registerWeb('/mcp/audit', AuditedServer::class, ['auditRefusal']);
    Registrar::getInstance()->registerWeb('/mcp/plain', ExampleServer::class, ['auditRefusal']);
});

it('records unauthorized refusals with the called tool', function (): void {
    $records = [];
    $listener = collectAuditEvents($records);

    try {
        $request = auditRefusalRequest(
            ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'say-hi-tool', 'arguments' => ['name' => 'Bob']]],
            ['serverUri' => 'mcp/audit'],
        );
        $response = (new AuditRefusalMiddleware())->process($request, auditRefusalHandler(401));

        expect($response->getStatusCode())->toBe(401);
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray([
            'direction' => 'in',
            'method' => 'tools/call',
            'name' => 'say-hi-tool',
            'outcome' => 'unauthorized',
            'identity' => null,
            'request' => '7',
            'arguments' => ['name' => 'Bob'],
        ]);
});

it('records insufficient scope refusals', function (): void {
    $records = [];
    $listener = collectAuditEvents($records);

    try {
        $request = auditRefusalRequest(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'say-hi-tool']],
            ['serverUri' => 'mcp/audit'],
        );
        $response = (new AuditRefusalMiddleware())->process($request, auditRefusalHandler(403));

        expect($response->getStatusCode())->toBe(403);
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0]['outcome'])->toBe('insufficient_scope');
});

it('ignores successful responses', function (): void {
    $records = [];
    $listener = collectAuditEvents($records);

    try {
        $request = auditRefusalRequest(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'say-hi-tool']],
            ['serverUri' => 'mcp/audit'],
        );
        (new AuditRefusalMiddleware())->process($request, auditRefusalHandler(200));
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toBeEmpty();
});

it('ignores servers without auditing', function (): void {
    $records = [];
    $listener = collectAuditEvents($records);

    try {
        $request = auditRefusalRequest(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'say-hi-tool']],
            ['serverUri' => 'mcp/plain'],
        );
        (new AuditRefusalMiddleware())->process($request, auditRefusalHandler(401));
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toBeEmpty();
});

it('ignores non JSON-RPC requests', function (): void {
    $records = [];
    $listener = collectAuditEvents($records);

    try {
        $request = auditRefusalRequest([], ['serverUri' => 'mcp/audit']);
        (new AuditRefusalMiddleware())->process($request, auditRefusalHandler(401));
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toBeEmpty();
});
