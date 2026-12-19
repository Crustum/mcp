<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Mcp\Request;
use Crustum\Mcp\Schema\Implementation;
use Crustum\Mcp\Server\Authorization\AllowAllToolAuthorizer;
use Crustum\Mcp\Server\Authorization\ToolGate;
use Crustum\Mcp\Server\ServerContext;
use Crustum\Mcp\Support\ContainerRegistry;
use Crustum\Mcp\Support\McpContainerBindings;
use Crustum\Mcp\Test\Fixtures\AllowListAuthorizer;

beforeEach(function (): void {
    Configure::delete('Mcp.authorization.authorizer');
    Configure::delete('Mcp.authorization.trusted');
});

afterEach(function (): void {
    Configure::delete('Mcp.authorization.authorizer');
    Configure::delete('Mcp.authorization.trusted');
});

it('allows and denies calls through the authorizer', function (): void {
    $gate = new ToolGate(new AllowListAuthorizer(['say-hi-tool']), 'user-1');

    expect($gate->allows('say-hi-tool'))->toBeTrue()
        ->and($gate->allows('current-time-tool'))->toBeFalse();
});

it('passes the identity to the authorizer', function (): void {
    $authorizer = new AllowListAuthorizer(['say-hi-tool']);
    $gate = new ToolGate($authorizer, 'user-1');

    $gate->allows('say-hi-tool');

    expect($authorizer->lastIdentity)->toBe('user-1');
});

it('skips the authorizer when trusted', function (): void {
    $authorizer = new AllowListAuthorizer([]);
    $gate = new ToolGate($authorizer, null, true);

    expect($gate->allows('anything'))->toBeTrue()
        ->and($authorizer->lastIdentity)->toBeNull();
});

it('resolves allow-all by default', function (): void {
    expect(ToolGate::resolveAuthorizer(null))->toBeInstanceOf(AllowAllToolAuthorizer::class);
});

it('resolves an authorizer instance as-is', function (): void {
    $authorizer = new AllowListAuthorizer(['say-hi-tool']);

    expect(ToolGate::resolveAuthorizer($authorizer))->toBe($authorizer);
});

it('resolves an authorizer class-string', function (): void {
    $authorizer = ToolGate::resolveAuthorizer(AllowListAuthorizer::class);

    expect($authorizer)->toBeInstanceOf(AllowListAuthorizer::class);
});

it('resolves the configured shared authorizer', function (): void {
    $authorizer = new AllowListAuthorizer(['say-hi-tool']);
    Configure::write('Mcp.authorization.authorizer', $authorizer);

    expect(ToolGate::resolveAuthorizer(null))->toBe($authorizer);
});

it('resolves a configured class-string through the container', function (): void {
    $authorizer = new AllowListAuthorizer(['say-hi-tool']);
    ContainerRegistry::getInstance()->addShared(AllowListAuthorizer::class, $authorizer);
    Configure::write('Mcp.authorization.authorizer', AllowListAuthorizer::class);

    try {
        expect(ToolGate::resolveAuthorizer(null))->toBe($authorizer);
    } finally {
        ContainerRegistry::setInstance(null);
    }
});

it('fails closed on an unknown authorizer class-string', function (): void {
    ToolGate::resolveAuthorizer('Does\\Not\\Exist\\Authorizer');
})->throws(InvalidArgumentException::class, 'MCP tool authorizer');

it('fails closed on a configured value of the wrong type', function (): void {
    ToolGate::resolveAuthorizer(new stdClass());
})->throws(InvalidArgumentException::class, 'MCP tool authorizer');

it('reads the identity from the container-bound request', function (): void {
    $container = ContainerRegistry::getInstance();
    $request = new Request([]);
    $request->setIdentity('user-1');
    McpContainerBindings::bindRequest($container, $request);

    try {
        $authorizer = new AllowListAuthorizer(['say-hi-tool']);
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
            authorizer: $authorizer,
        );

        expect(ToolGate::forContext($context)->allows('say-hi-tool'))->toBeTrue()
            ->and($authorizer->lastIdentity)->toBe('user-1');
    } finally {
        McpContainerBindings::releaseRequest($container);
    }
});
