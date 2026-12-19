<?php
declare(strict_types=1);

use Cake\Log\Engine\ArrayLog;
use Cake\Log\Log;
use Crustum\Mcp\Server\Audit\AuditLogger;

afterEach(function (): void {
    Log::drop('audit_logger_test');
});

it('forces the audit scope and forwards the level', function (): void {
    Log::setConfig('audit_logger_test', [
        'className' => ArrayLog::class,
        'scopes' => ['mcp_audit'],
    ]);

    (new AuditLogger())->warning('something happened');

    /** @var \Cake\Log\Engine\ArrayLog $engine */
    $engine = Log::engine('audit_logger_test');
    $lines = $engine->read();

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toContain('something happened');
});

it('flattens extra context into the line', function (): void {
    Log::setConfig('audit_logger_test', [
        'className' => ArrayLog::class,
        'scopes' => ['mcp_audit'],
    ]);

    (new AuditLogger())->info('call finished', [
        'tool' => 'find_order',
        'extra' => new RuntimeException('boom'),
    ]);

    /** @var \Cake\Log\Engine\ArrayLog $engine */
    $engine = Log::engine('audit_logger_test');
    $lines = $engine->read();

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toContain('tool=find_order')
        ->and($lines[0])->toContain('boom');
});

it('keeps an explicitly configured scope', function (): void {
    Log::setConfig('audit_logger_test', [
        'className' => ArrayLog::class,
        'scopes' => ['other'],
    ]);

    (new AuditLogger())->info('call finished', ['scope' => ['other']]);

    /** @var \Cake\Log\Engine\ArrayLog $engine */
    $engine = Log::engine('audit_logger_test');

    expect($engine->read())->toHaveCount(1);
});
