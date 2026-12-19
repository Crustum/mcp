<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Crustum\Mcp\Controller\OAuthRegisterController;
use Crustum\Mcp\Server\Middleware\TesseraOAuthMiddleware;
use Crustum\Mcp\Server\Registrar;
use Crustum\Tessera\Tessera;
use JMac\Testing\Double;
use League\OAuth2\Server\ResourceServer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Capture the request passed down the middleware chain.
 *
 * @param \Psr\Http\Message\ServerRequestInterface|null $captured Captured request
 * @return \Psr\Http\Server\RequestHandlerInterface
 */
function customOAuthHandler(?ServerRequestInterface &$captured = null): RequestHandlerInterface
{
    return new class ($captured) implements RequestHandlerInterface
    {
        /**
         * @param \Psr\Http\Message\ServerRequestInterface|null $captured Captured request
         */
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

beforeEach(function (): void {
    resetMcpRegistrarState();
});

it('defaults to the tessera backend with the mcp scope', function (): void {
    expect(Registrar::oauthBackend())->toBe(Registrar::BACKEND_TESSERA)
        ->and(Registrar::oauthScopes())->toBe([Registrar::OAUTH_SCOPE])
        ->and(Registrar::requiredScopes())->toBe([Registrar::OAUTH_SCOPE]);
});

it('normalizes the configured backend name', function (): void {
    Configure::write('Mcp.oauth.backend', 'Custom');

    expect(Registrar::oauthBackend())->toBe('custom');
});

it('advertises configured scopes on a custom backend', function (): void {
    Configure::write('Mcp.oauth.backend', 'custom');
    Configure::write('Mcp.oauth.scopes', ['content:read', 'content:write']);

    expect(Registrar::oauthScopes())->toBe(['content:read', 'content:write'])
        ->and(Registrar::requiredScopes())->toBe(['content:read', 'content:write']);
});

it('ignores non-string scopes', function (): void {
    Configure::write('Mcp.oauth.backend', 'custom');
    Configure::write('Mcp.oauth.scopes', ['content:read', 42, '', null]);

    expect(Registrar::oauthScopes())->toBe(['content:read']);
});

it('falls back to mcp:use when no custom scopes are configured', function (): void {
    Configure::write('Mcp.oauth.backend', 'custom');
    Configure::write('Mcp.oauth.scopes', []);

    expect(Registrar::oauthScopes())->toBe([Registrar::OAUTH_SCOPE]);
});

it('allows disabling middleware scope enforcement', function (): void {
    Configure::write('Mcp.oauth.backend', 'custom');
    Configure::write('Mcp.oauth.scopes', ['content:read']);
    Configure::write('Mcp.oauth.required_scopes', []);

    expect(Registrar::requiredScopes())->toBe([]);
});

it('does not touch tessera scopes on a custom backend', function (): void {
    Tessera::$scopes = ['existing' => 'Existing'];
    Configure::write('Mcp.oauth.backend', 'custom');

    expect(Registrar::ensureMcpScope())->toBe([])
        ->and(Tessera::$scopes)->toBe(['existing' => 'Existing']);
});

it('still seeds the mcp scope on the tessera backend', function (): void {
    Tessera::$scopes = [];

    expect(Registrar::ensureMcpScope())->toHaveKey(Registrar::OAUTH_SCOPE)
        ->and(Tessera::$scopes)->toHaveKey(Registrar::OAUTH_SCOPE);
});

it('prefers explicit endpoints on any backend', function (): void {
    Configure::write('Mcp.oauth.backend', 'custom');
    Configure::write('Mcp.oauth.authorization_endpoint', 'https://auth.example.com/authorize');
    Configure::write('Mcp.oauth.token_endpoint', 'https://auth.example.com/token');

    $metadata = Registrar::authorizationServerMetadata('oauth');

    expect($metadata['authorization_endpoint'])->toBe('https://auth.example.com/authorize')
        ->and($metadata['token_endpoint'])->toBe('https://auth.example.com/token')
        ->and($metadata['scopes_supported'])->toBe([Registrar::OAUTH_SCOPE]);
});

it('advertises custom scopes in metadata', function (): void {
    Configure::write('Mcp.oauth.backend', 'custom');
    Configure::write('Mcp.oauth.scopes', ['content:read']);
    Configure::write('Mcp.authorization_server', 'https://auth.example.com');
    Configure::write('Mcp.oauth.authorization_endpoint', 'https://auth.example.com/authorize');
    Configure::write('Mcp.oauth.token_endpoint', 'https://auth.example.com/token');
    Configure::write('App.fullBaseUrl', 'https://mcp.example.com');

    $serverMetadata = Registrar::authorizationServerMetadata('oauth');
    $resourceMetadata = Registrar::protectedResourceMetadata('mcp/weather');

    expect($serverMetadata['scopes_supported'])->toBe(['content:read'])
        ->and($resourceMetadata['scopes_supported'])->toBe(['content:read']);
});

it('enforces constructor scopes instead of mcp:use', function (): void {
    $server = Double::for(ResourceServer::class);
    $server->expects('validateAuthenticatedRequest')
        ->resolves(static fn(ServerRequestInterface $request): ServerRequestInterface => $request
            ->withAttribute('oauth_user_id', null)
            ->withAttribute('oauth_scopes', ['content:read']));

    $middleware = new TesseraOAuthMiddleware($server, null, ['content:read']);
    $response = $middleware->process(new ServerRequest(), customOAuthHandler());

    expect($response->getStatusCode())->toBe(200);
});

it('reports the missing custom scope', function (): void {
    $server = Double::for(ResourceServer::class);
    $server->expects('validateAuthenticatedRequest')
        ->resolves(static fn(ServerRequestInterface $request): ServerRequestInterface => $request
            ->withAttribute('oauth_user_id', null)
            ->withAttribute('oauth_scopes', ['other']));

    $middleware = new TesseraOAuthMiddleware($server, null, ['content:read']);
    $response = $middleware->process(new ServerRequest(), customOAuthHandler());

    expect($response->getStatusCode())->toBe(403);
    expect(json_decode((string)$response->getBody(), true))->toMatchArray([
        'error' => 'invalid_scope',
        'message' => 'Token is missing required scope content:read',
    ]);
});

it('reads required scopes from config when not passed explicitly', function (): void {
    Configure::write('Mcp.oauth.required_scopes', ['content:write']);

    $server = Double::for(ResourceServer::class);
    $server->expects('validateAuthenticatedRequest')
        ->resolves(static fn(ServerRequestInterface $request): ServerRequestInterface => $request
            ->withAttribute('oauth_user_id', null)
            ->withAttribute('oauth_scopes', ['content:read']));

    $middleware = new TesseraOAuthMiddleware($server, static fn(): null => null);
    $response = $middleware->process(new ServerRequest(), customOAuthHandler());

    expect($response->getStatusCode())->toBe(403);
});

it('refuses dynamic registration on a custom backend', function (): void {
    Configure::write('Mcp.oauth.backend', 'custom');

    $controller = new OAuthRegisterController(new ServerRequest([
        'environment' => ['REQUEST_METHOD' => 'POST'],
        'post' => ['redirect_uris' => ['https://example.com/callback']],
    ]));
    $response = $controller->register();
    $body = json_decode((string)$response->getBody(), true);

    expect($response->getStatusCode())->toBe(501)
        ->and($body['error'])->toBe('server_error');
});
