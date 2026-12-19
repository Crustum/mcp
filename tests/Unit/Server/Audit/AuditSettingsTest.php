<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Mcp\Server\Audit\AuditSettings;

beforeEach(function (): void {
    foreach (['log', 'arguments', 'redact', 'maxLength'] as $key) {
        Configure::delete("Mcp.audit.{$key}");
    }
});

afterEach(function (): void {
    foreach (['log', 'arguments', 'redact', 'maxLength'] as $key) {
        Configure::delete("Mcp.audit.{$key}");
    }
});

it('resolves null when the server opts out', function (): void {
    expect(AuditSettings::resolve(null))->toBeNull();
});

it('resolves shared knob defaults', function (): void {
    $resolved = AuditSettings::resolve(new AuditSettings());

    expect($resolved)->not->toBeNull()
        ->and($resolved->methods)->toBe(['tools/call'])
        ->and($resolved->log)->toBeTrue()
        ->and($resolved->arguments)->toBeTrue()
        ->and($resolved->redact)->toBe([])
        ->and($resolved->maxLength)->toBe(200);
});

it('lets server settings win over shared knobs', function (): void {
    Configure::write('Mcp.audit.log', false);
    Configure::write('Mcp.audit.redact', ['token']);
    Configure::write('Mcp.audit.maxLength', 10);

    $resolved = AuditSettings::resolve(new AuditSettings(
        methods: ['tools/call', 'prompts/get'],
        log: true,
        redact: ['password'],
    ));

    expect($resolved->methods)->toBe(['tools/call', 'prompts/get'])
        ->and($resolved->log)->toBeTrue()
        ->and($resolved->redact)->toBe(['token', 'password'])
        ->and($resolved->maxLength)->toBe(10);
});

it('rejects unknown methods', function (): void {
    new AuditSettings(methods: ['tools/dance']);
})->throws(InvalidArgumentException::class, 'Unknown MCP audit method');

it('rejects empty methods', function (): void {
    new AuditSettings(methods: []);
})->throws(InvalidArgumentException::class, 'must not be empty');

it('rejects invalid redact names', function (): void {
    new AuditSettings(redact: ['ok', 42]);
})->throws(InvalidArgumentException::class);

it('rejects a negative max length', function (): void {
    new AuditSettings(maxLength: -1);
})->throws(InvalidArgumentException::class);

it('fails closed on invalid shared knobs', function (): void {
    Configure::write('Mcp.audit.log', 'yes');

    AuditSettings::resolve(new AuditSettings());
})->throws(InvalidArgumentException::class);

it('builds client settings with every call method by default', function (): void {
    $settings = AuditSettings::forClient();

    expect($settings->methods)->toBe(['tools/call', 'prompts/get', 'resources/read'])
        ->and($settings->log)->toBeTrue();
});

it('builds client settings with overrides', function (): void {
    $settings = AuditSettings::forClient(['methods' => ['tools/call'], 'redact' => ['apiKey'], 'log' => false]);

    expect($settings->methods)->toBe(['tools/call'])
        ->and($settings->redact)->toBe(['apiKey'])
        ->and($settings->log)->toBeFalse();
});

it('rejects invalid client overrides', function (): void {
    AuditSettings::forClient(['log' => 'yes']);
})->throws(InvalidArgumentException::class);
