<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Mcp\Server\OAuth\BackendFactory;
use Crustum\Mcp\Server\OAuth\CakeDcBackend;
use Crustum\Mcp\Server\OAuth\CustomBackend;
use Crustum\Mcp\Server\OAuth\TesseraBackend;
use Crustum\Mcp\Server\Registrar;

beforeEach(function (): void {
    resetMcpRegistrarState();
    Configure::delete('Mcp.oauth.resource');
    Configure::delete('OAuthServer.resources');
});

it('resolves explicit tessera backend', function (): void {
    Configure::write('Mcp.oauth.backend', 'tessera');

    expect(Registrar::oauthBackend())->toBe('tessera')
        ->and(BackendFactory::make())->toBeInstanceOf(TesseraBackend::class);
});

it('resolves explicit cakedc backend', function (): void {
    Configure::write('Mcp.oauth.backend', 'cakedc');

    expect(Registrar::oauthBackend())->toBe('cakedc')
        ->and(BackendFactory::make())->toBeInstanceOf(CakeDcBackend::class);
});

it('resolves explicit custom backend', function (): void {
    Configure::write('Mcp.oauth.backend', 'custom');

    expect(Registrar::oauthBackend())->toBe('custom')
        ->and(BackendFactory::make())->toBeInstanceOf(CustomBackend::class);
});

it('auto-detects tessera when installed', function (): void {
    Configure::delete('Mcp.oauth.backend');

    if (!class_exists(\Crustum\Tessera\Tessera::class)) {
        $this->markTestSkipped('Tessera is not installed.');
    }

    expect(Registrar::oauthBackend())->toBe('tessera');
});

it('treats auto string like null', function (): void {
    Configure::write('Mcp.oauth.backend', 'auto');

    expect(BackendFactory::backend())->toBe('auto')
        ->and(BackendFactory::resolved())->toBe(Registrar::oauthBackend());
});

it('rejects unknown backend', function (): void {
    Configure::write('Mcp.oauth.backend', 'unknown');

    expect(fn (): string => BackendFactory::backend())->toThrow(InvalidArgumentException::class);
    expect(fn (): string => Registrar::oauthBackend())->toThrow(InvalidArgumentException::class);
});

it('tessera backend supports dynamic registration', function (): void {
    expect(BackendFactory::make('tessera')->supportsDynamicRegistration())->toBeTrue();
});

it('cakedc backend does not support dynamic registration', function (): void {
    expect(BackendFactory::make('cakedc')->supportsDynamicRegistration())->toBeFalse();
});

it('custom backend does not support dynamic registration', function (): void {
    expect(BackendFactory::make('custom')->supportsDynamicRegistration())->toBeFalse();
});

it('tessera backend defaults to mcp scope', function (): void {
    Configure::write('Mcp.oauth.backend', 'tessera');

    expect(Registrar::oauthScopes())->toBe(['mcp:use'])
        ->and(Registrar::requiredScopes())->toBe(['mcp:use']);
});

it('cakedc backend reads resource scopes from host config', function (): void {
    Configure::write('Mcp.oauth.backend', 'cakedc');
    Configure::write('OAuthServer.resources', [
        'https://example.com/mcp' => [
            'name' => 'Example MCP',
            'scopes' => [
                'content:read' => 'Read posts',
                'content:write' => 'Edit posts',
            ],
        ],
    ]);

    expect(Registrar::oauthScopes())->toBe(['content:read', 'content:write']);
});

it('cakedc backend prefers explicit scopes over resource scopes', function (): void {
    Configure::write('Mcp.oauth.backend', 'cakedc');
    Configure::write('Mcp.oauth.scopes', ['custom:scope']);
    Configure::write('OAuthServer.resources', [
        'https://example.com/mcp' => [
            'name' => 'Example MCP',
            'scopes' => ['content:read' => 'Read'],
        ],
    ]);

    expect(Registrar::oauthScopes())->toBe(['custom:scope']);
});
