<?php
declare(strict_types=1);

use Cake\Event\EventManager;
use Cake\Log\Engine\ArrayLog;
use Cake\Log\Log;
use Crustum\Mcp\Schema\Implementation;
use Crustum\Mcp\Server\Audit\AuditRecorder;
use Crustum\Mcp\Server\Audit\AuditSettings;
use Crustum\Mcp\Server\Audit\AuditWriter;
use Crustum\Mcp\Server\Authorization\AllowAllToolAuthorizer;
use Crustum\Mcp\Server\Methods\CallTool;
use Crustum\Mcp\Server\ServerContext;
use Crustum\Mcp\Test\Fixtures\StreamingTool;
use Crustum\Mcp\Transport\JsonRpcRequest;

/**
 * Collect dispatched audit records.
 *
 * @param array<int, array<string, mixed>> $records Collected records
 * @return callable Listener to detach after the test
 */
function collectAuditRecords(array &$records): callable
{
    $listener = static function (object $event) use (&$records): void {
        $records[] = $event->getData();
    };
    EventManager::instance()->on(AuditRecorder::EVENT_NAME, $listener);

    return $listener;
}

/**
 * Build resolved audit settings (server value merged over shared defaults).
 *
 * @param mixed ...$args Named AuditSettings constructor arguments
 * @return AuditSettings
 */
function auditSettings(...$args): AuditSettings
{
    $resolved = AuditSettings::resolve(
        new AuditSettings(...$args),
    );

    assert($resolved instanceof AuditSettings);

    return $resolved;
}

afterEach(function (): void {
    Log::drop('audit_test');
});

it('returns null when auditing is disabled or the method is not listed', function (): void {
    expect(AuditRecorder::forMethod(null, 'in', 'tools/call', null, 1))->toBeNull();

    $settings = auditSettings(methods: ['tools/call']);

    expect(AuditRecorder::forMethod($settings, 'in', 'prompts/get', null, 1))->toBeNull()
        ->and(AuditRecorder::forMethod($settings, 'in', 'tools/call', null, 1))->not->toBeNull();
});

it('dispatches one event per recorded call', function (): void {
    $records = [];
    $listener = collectAuditRecords($records);

    try {
        $recorder = AuditRecorder::forMethod(auditSettings(), 'in', 'tools/call', 'user-1', 7);
        $recorder->record('say-hi-tool', 'ok', ['name' => 'Bob']);
    } finally {
        EventManager::instance()->off(AuditRecorder::EVENT_NAME, $listener);
    }

    expect($records)->toHaveCount(1);
    expect($records[0])->toMatchArray([
        'direction' => 'in',
        'method' => 'tools/call',
        'name' => 'say-hi-tool',
        'outcome' => 'ok',
        'identity' => 'user-1',
        'request' => '7',
        'arguments' => ['name' => 'Bob'],
        'error' => null,
    ])->and($records[0]['durationMs'])->toBeFloat();
});

it('redacts sensitive arguments at any depth and case', function (): void {
    $records = [];
    $listener = collectAuditRecords($records);

    try {
        $recorder = AuditRecorder::forMethod(
            auditSettings(redact: ['token']),
            'in',
            'tools/call',
            null,
            1,
        );
        $recorder->record('x', 'ok', [
            'token' => 'a',
            'nested' => ['TOKEN' => 'b', 'other' => 'c'],
        ]);
    } finally {
        EventManager::instance()->off(AuditRecorder::EVENT_NAME, $listener);
    }

    expect($records[0]['arguments'])->toBe([
        'token' => '[redacted]',
        'nested' => ['TOKEN' => '[redacted]', 'other' => 'c'],
    ]);
});

it('cuts long strings and caps huge payloads', function (): void {
    $records = [];
    $listener = collectAuditRecords($records);

    try {
        $recorder = AuditRecorder::forMethod(auditSettings(maxLength: 3), 'in', 'tools/call', null, 1);
        $recorder->record('x', 'ok', ['note' => 'abcdef']);

        $big = [];
        foreach (range(0, 14) as $index) {
            $big["key{$index}"] = str_repeat('a', 300);
        }

        $recorder = AuditRecorder::forMethod(auditSettings(), 'in', 'tools/call', null, 2);
        $recorder->record('x', 'ok', $big);
    } finally {
        EventManager::instance()->off(AuditRecorder::EVENT_NAME, $listener);
    }

    expect($records[0]['arguments'])->toBe(['note' => 'abc...'])
        ->and($records[1]['arguments'])->toBe(['truncated' => true]);
});

it('skips arguments entirely when disabled', function (): void {
    $records = [];
    $listener = collectAuditRecords($records);

    try {
        $recorder = AuditRecorder::forMethod(auditSettings(arguments: false), 'in', 'tools/call', null, 1);
        $recorder->record('x', 'ok', ['name' => 'Bob']);
    } finally {
        EventManager::instance()->off(AuditRecorder::EVENT_NAME, $listener);
    }

    expect($records[0]['arguments'])->toBe([]);
});

it('records streamed calls on completion', function (): void {
    $records = [];
    $listener = collectAuditRecords($records);

    $context = new ServerContext(
        supportedProtocolVersions: ['2025-03-26'],
        serverCapabilities: [],
        implementation: new Implementation('test', '1.0.0'),
        instructions: 'test',
        maxPaginationLength: 50,
        defaultPaginationLength: 5,
        tools: [StreamingTool::class],
        resources: [],
        prompts: [],
        authorizer: new AllowAllToolAuthorizer(),
        trusted: false,
        audit: auditSettings(),
    );
    $request = JsonRpcRequest::from([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'streaming-tool', 'arguments' => ['count' => 2]],
    ]);

    try {
        $response = (new CallTool())->handle($request, $context);

        expect($response)->toBeInstanceOf(Generator::class);

        $frames = iterator_to_array($response);

        expect($frames)->not->toBeEmpty();
    } finally {
        EventManager::instance()->off(AuditRecorder::EVENT_NAME, $listener);
    }

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray(['name' => 'streaming-tool', 'outcome' => 'ok'])
        ->and($records[0]['durationMs'])->toBeFloat();
});

it('merges per-tool redaction without touching the base settings', function (): void {
    $settings = auditSettings(redact: ['token']);
    $recorder = AuditRecorder::forMethod($settings, 'in', 'tools/call', null, 1);
    $merged = $recorder->withRedact(['password']);

    $records = [];
    $listener = collectAuditRecords($records);

    try {
        $merged->record('x', 'ok', ['token' => 'a', 'password' => 'b', 'other' => 'c']);
    } finally {
        EventManager::instance()->off(AuditRecorder::EVENT_NAME, $listener);
    }

    expect($records[0]['arguments'])->toBe(['token' => '[redacted]', 'password' => '[redacted]', 'other' => 'c']);
});

it('does not break the call when a listener throws', function (): void {
    $listener = static function (): void {
        throw new RuntimeException('audit sink is down');
    };
    EventManager::instance()->on(AuditRecorder::EVENT_NAME, $listener);

    try {
        $recorder = AuditRecorder::forMethod(auditSettings(), 'in', 'tools/call', null, 1);
        $recorder->record('x', 'ok', []);
    } finally {
        EventManager::instance()->off(AuditRecorder::EVENT_NAME, $listener);
    }

    expect(true)->toBeTrue();
});

it('writes one scoped log line per record', function (): void {
    Log::setConfig('audit_test', [
        'className' => ArrayLog::class,
        'scopes' => ['mcp_audit'],
    ]);

    (new AuditWriter())->write([
        'direction' => 'in',
        'method' => 'tools/call',
        'name' => 'say-hi-tool',
        'outcome' => 'ok',
        'identity' => '12',
        'client' => null,
        'session' => null,
        'request' => '2',
        'arguments' => ['name' => 'Bob'],
        'error' => null,
        'durationMs' => 34.0,
    ]);

    $lines = Log::engine('audit_test')->read();

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toContain('MCP in tools/call say-hi-tool ok')
        ->and($lines[0])->toContain('identity=12')
        ->and($lines[0])->toContain('args={"name":"Bob"}');
});

it('maps outcomes to log levels', function (): void {
    Log::setConfig('audit_info', [
        'className' => ArrayLog::class,
        'scopes' => ['mcp_audit'],
        'levels' => ['info'],
    ]);
    Log::setConfig('audit_notice', [
        'className' => ArrayLog::class,
        'scopes' => ['mcp_audit'],
        'levels' => ['notice'],
    ]);
    Log::setConfig('audit_warn', [
        'className' => ArrayLog::class,
        'scopes' => ['mcp_audit'],
        'levels' => ['warning'],
    ]);

    $writer = new AuditWriter();
    $base = [
        'direction' => 'in',
        'method' => 'tools/call',
        'name' => 'x',
        'identity' => null,
        'client' => null,
        'session' => null,
        'request' => null,
        'arguments' => [],
        'error' => null,
        'durationMs' => 1.0,
    ];

    $writer->write([...$base, 'outcome' => 'ok']);
    $writer->write([...$base, 'outcome' => 'tool_error']);
    $writer->write([...$base, 'outcome' => 'denied']);

    /** @var \Cake\Log\Engine\ArrayLog $info */
    $info = Log::engine('audit_info');
    /** @var \Cake\Log\Engine\ArrayLog $notice */
    $notice = Log::engine('audit_notice');
    /** @var \Cake\Log\Engine\ArrayLog $warn */
    $warn = Log::engine('audit_warn');

    $infoLines = $info->read();
    $noticeLines = $notice->read();
    $warnLines = $warn->read();

    Log::drop('audit_info');
    Log::drop('audit_notice');
    Log::drop('audit_warn');

    expect($infoLines)->toHaveCount(1)
        ->and($noticeLines)->toHaveCount(1)
        ->and($warnLines)->toHaveCount(1);
});
