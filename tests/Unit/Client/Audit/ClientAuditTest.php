<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Mcp\Client;
use Crustum\Mcp\Client\ClientManager;
use Crustum\Mcp\Client\Exception\AuthorizationRequiredException;
use Crustum\Mcp\Test\Fixtures\Client\FakeTransport;

beforeEach(function (): void {
    ClientManager::setInstance(new ClientManager());
    Configure::delete('Mcp.audit.client_identity');
    Configure::delete('Mcp.audit.redact');
});

afterEach(function (): void {
    ClientManager::setInstance(new ClientManager());
    Configure::delete('Mcp.audit.client_identity');
    Configure::delete('Mcp.audit.redact');
});

/**
 * Build a failed tools/call result payload.
 *
 * @param int $id Response identifier
 * @param string $text Error text
 * @return string
 */
function failingToolCallResponse(int $id, string $text): string
{
    return (string)json_encode([
        'jsonrpc' => '2.0',
        'id' => $id,
        'result' => [
            'resultType' => 'complete',
            'content' => [['type' => 'text', 'text' => $text]],
            'isError' => true,
        ],
    ]);
}

it('records outgoing tool calls', function (): void {
    $transport = new FakeTransport();
    $transport->responses[] = initializeResponse();
    $transport->responses[] = toolCallResponse(2, 'done');

    $records = [];
    $listener = collectAuditEvents($records);

    try {
        $result = (new Client($transport))->withAudit()->callTool('execute_sql', ['query' => 'select 1']);

        expect($result->text())->toBe('done');
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1);
    expect($records[0])->toMatchArray([
        'direction' => 'out',
        'method' => 'tools/call',
        'name' => 'execute_sql',
        'outcome' => 'ok',
        'arguments' => ['query' => 'select 1'],
        'error' => null,
    ])->and($records[0]['durationMs'])->toBeFloat();
});

it('tags records with the named client', function (): void {
    $transport = new FakeTransport();
    $transport->responses[] = initializeResponse();
    $transport->responses[] = toolCallResponse(2, 'done');

    ClientManager::getInstance()->registerClient(
        'warehouse',
        static fn(): Client => (new Client($transport))->withAudit(),
    );

    $records = [];
    $listener = collectAuditEvents($records);

    try {
        ClientManager::getInstance()->client('warehouse')->callTool('execute_sql', []);
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0]['client'])->toBe('warehouse');
});

it('records tool errors with the first text', function (): void {
    $transport = new FakeTransport();
    $transport->responses[] = initializeResponse();
    $transport->responses[] = failingToolCallResponse(2, 'bad query');

    $records = [];
    $listener = collectAuditEvents($records);

    try {
        $result = (new Client($transport))->withAudit()->callTool('execute_sql', []);

        expect($result->isError)->toBeTrue();
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray(['outcome' => 'tool_error', 'error' => 'bad query']);
});

it('records unauthorized calls', function (): void {
    $transport = new FakeTransport();
    $transport->throwOnNextSend = new AuthorizationRequiredException();

    $records = [];
    $listener = collectAuditEvents($records);

    try {
        (new Client($transport))->withAudit()->callTool('execute_sql', []);
        expect(false)->toBeTrue('Unauthorized call did not throw.');
    } catch (AuthorizationRequiredException) {
        expect(true)->toBeTrue();
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0]['outcome'])->toBe('unauthorized');
});

it('records transport errors', function (): void {
    $transport = new FakeTransport();
    $transport->throwOnNextSend = new RuntimeException('connection reset');

    $records = [];
    $listener = collectAuditEvents($records);

    try {
        (new Client($transport))->withAudit()->callTool('execute_sql', []);
        expect(false)->toBeTrue('Failing call did not throw.');
    } catch (RuntimeException) {
        expect(true)->toBeTrue();
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray(['outcome' => 'error', 'error' => 'connection reset']);
});

it('records prompt and resource calls', function (): void {
    $transport = new FakeTransport();
    $transport->responses[] = initializeResponse();
    $transport->responses[] = json_encode([
        'jsonrpc' => '2.0',
        'id' => 2,
        'result' => [
            'description' => 'A greeting prompt',
            'messages' => [
                ['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Hello, John!']],
            ],
        ],
    ]);

    $records = [];
    $listener = collectAuditEvents($records);

    try {
        (new Client($transport))->withAudit()->getPrompt('greeting', ['name' => 'John']);
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray(['method' => 'prompts/get', 'name' => 'greeting', 'outcome' => 'ok']);
});

it('only audits configured methods', function (): void {
    $transport = new FakeTransport();
    $transport->responses[] = initializeResponse();
    $transport->responses[] = json_encode([
        'jsonrpc' => '2.0',
        'id' => 2,
        'result' => [
            'description' => 'A greeting prompt',
            'messages' => [],
        ],
    ]);

    $records = [];
    $listener = collectAuditEvents($records);

    try {
        (new Client($transport))->withAudit(['methods' => ['tools/call']])->getPrompt('greeting');
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toBeEmpty();
});

it('resolves the calling identity through shared config', function (): void {
    Configure::write('Mcp.audit.client_identity', static fn(string $client, string $method): string => "{$client}:{$method}");

    $transport = new FakeTransport();
    $transport->responses[] = initializeResponse();
    $transport->responses[] = toolCallResponse(2, 'done');

    $records = [];
    $listener = collectAuditEvents($records);

    try {
        (new Client($transport))->withAudit()->callTool('execute_sql', []);
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records[0]['identity'])->toBe('local:tools/call');
});

it('leaves unaudited clients silent', function (): void {
    $transport = new FakeTransport();
    $transport->responses[] = initializeResponse();
    $transport->responses[] = toolCallResponse(2, 'done');

    $records = [];
    $listener = collectAuditEvents($records);

    try {
        (new Client($transport))->callTool('execute_sql', []);
    } finally {
        releaseAuditEvents($listener);
    }

    expect($records)->toBeEmpty();
});
