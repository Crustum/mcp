<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Crustum\Mcp\Event\McpRequestBuildingEvent;
use Crustum\Mcp\Request;
use Crustum\Mcp\Server\Middleware\CakeDcOAuthMiddleware;
use Crustum\Mcp\Server\Registrar;
use Crustum\Mcp\Transport\JsonRpcRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

beforeEach(function (): void {
    resetMcpRegistrarState();
    Configure::delete('Mcp.oauth.resource');
    Configure::write('Mcp.oauth.backend', 'cakedc');
});

function cakeDcTestHandler(?ServerRequestInterface &$captured = null): RequestHandlerInterface
{
    return new class ($captured) implements RequestHandlerInterface {
        public function __construct(private ?ServerRequestInterface &$captured)
        {
        }

        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            $this->captured = $request;

            return new Response(['status' => 200, 'body' => 'ok']);
        }
    };
}

it('answers 500 when CakeDC is not installed', function (): void {
    if (class_exists(\CakeDC\OAuthServer\OAuthServer::class)) {
        $this->markTestSkipped('CakeDC is installed.');
    }

    $middleware = new CakeDcOAuthMiddleware(resource: 'https://example.com/mcp');
    $request = new ServerRequest([
        'headers' => ['Authorization' => 'Bearer token123'],
    ]);

    $response = $middleware->process($request, cakeDcTestHandler());

    expect($response->getStatusCode())->toBe(500);
});

it('copies identity onto the MCP request', function (): void {
    $identity = new class {
        public function getIdentifier(): string
        {
            return 'user-1';
        }
    };

    $httpRequest = new ServerRequest();
    $httpRequest = $httpRequest->withAttribute(CakeDcOAuthMiddleware::IDENTITY_ATTRIBUTE, $identity);
    $mcpRequest = new Request([], null, null);
    $event = new McpRequestBuildingEvent(
        $mcpRequest,
        new JsonRpcRequest(1, 'tools/call', []),
        $httpRequest,
    );

    CakeDcOAuthMiddleware::applyIdentity($event);

    expect($mcpRequest->getIdentity())->toBe($identity);
});

it('resolves required scopes from config', function (): void {
    Configure::write('Mcp.oauth.required_scopes', ['content:read']);

    expect(Registrar::requiredScopes())->toBe(['content:read']);
});
