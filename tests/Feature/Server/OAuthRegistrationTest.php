<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\Http\ServerRequest;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;
use Cake\TestSuite\IntegrationTestTrait;
use Crustum\Mcp\Controller\OAuthRegisterController;
use Crustum\Tessera\ClientRepository;
use Crustum\Tessera\Model\Entity\Client;
use Crustum\Tessera\Tessera;

uses(IntegrationTestTrait::class);

beforeEach(function (): void {
    $this->configApplication(\TestApp\Application::class, [CONFIG]);
    Configure::write('ORM.mapJsonTypeForSqlite', true);
    Configure::write('App.fullBaseUrl', 'https://mcp.example.com');
    httpOAuthConfig();
    EventManager::instance()->off('Server.buildMiddleware');
    EventManager::instance()->on('Server.buildMiddleware', static function (): void {
        // The plugin bootstrap reloads config/mcp.php on every request,
        // wiping test Configure writes. Re-apply them after bootstrap.
        foreach (httpOAuthServerConfig() as $key => $value) {
            Configure::write($key, $value);
        }
    });
    // Routes load per request via TestApp pluginRoutes (config/routes.php);
    // named guards in Registrar::oauthRoutes() keep that idempotent.
    httpOAuthTable();
});

afterEach(function (): void {
    EventManager::instance()->off('Server.buildMiddleware');
    Configure::write('ORM.mapJsonTypeForSqlite', false);
    Router::resetRoutes();
    TableRegistry::getTableLocator()->clear();
});

/**
 * Store request-scoped plugin config applied after bootstrap reload.
 *
 * @param array<string, mixed>|null $config Config to store, or null to read
 * @return array<string, mixed>
 */
function httpOAuthServerConfig(?array $config = null): array
{
    static $stored = [];

    if ($config !== null) {
        $stored = $config;
    }

    return $stored;
}

/**
 * Set plugin config for the next dispatched requests.
 *
 * @param array<string, mixed> $overrides Config overrides
 * @return void
 */
function httpOAuthConfig(array $overrides = []): void
{
    httpOAuthServerConfig(array_merge([
        'Mcp.redirect_domains' => ['*'],
        'Mcp.custom_schemes' => [],
        'Mcp.stateless_clients' => false,
        'Mcp.authorization_server' => null,
        'Mcp.oauth.authorization_endpoint' => null,
        'Mcp.oauth.token_endpoint' => null,
    ], $overrides));
}

/**
 * Recreate the in-memory OAuth clients table for registration tests.
 *
 * @param list<string> $metadataColumns Metadata columns to include
 * @param bool $withScopes Whether to include the scopes column
 * @param bool $withGrantTypes Whether to include the grant_types column
 * @param string|null $scopesDefault Default value for the scopes column
 * @return void
 */
function httpOAuthTable(array $metadataColumns = ['logo_uri', 'client_uri'], bool $withScopes = true, bool $withGrantTypes = true, ?string $scopesDefault = null): void
{
    oauthTestCreateClientsTables($metadataColumns, $withScopes, $withGrantTypes, $scopesDefault);
}

/**
 * Count rows in the OAuth clients table.
 *
 * @return int
 */
function httpOAuthCount(): int
{
    return Tessera::clientsTable()->find()->count();
}

/**
 * Read the single OAuth client row created by a registration request.
 *
 * @return \Crustum\Tessera\Model\Entity\Client
 */
function httpOAuthRow(): Client
{
    return Tessera::clientsTable()->find()->firstOrFail();
}

/**
 * Decode the last integration response body.
 *
 * @param array<string, mixed> $body Response body
 * @return array<string, mixed>
 */
function httpOAuthBody(array $body): array
{
    return $body;
}

/**
 * Invoke a protected OAuthRegisterController method for unit testing.
 *
 * @param string $method Method name
 * @param array<int, mixed> $arguments Arguments
 * @return mixed
 */
function callOAuthRegister(string $method, array $arguments = []): mixed
{
    $controller = new OAuthRegisterController(new ServerRequest([
        'environment' => ['REQUEST_METHOD' => 'POST'],
    ]));
    $reflection = new ReflectionClass($controller);

    return $reflection->getMethod($method)->invoke($controller, ...$arguments);
}

it('handles oauth registration endpoint', function (): void {
    $this->post('/oauth/register', [
        'client_name' => 'Test Client',
        'redirect_uris' => ['http://localhost:3000/callback'],
    ]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['client_id'])->toBeString()->not->toBe('')
        ->and(httpOAuthBody($body))->toMatchArray([
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'redirect_uris' => ['http://localhost:3000/callback'],
            'scope' => 'mcp:use',
            'token_endpoint_auth_method' => 'none',
        ])
        ->and($body)->not->toHaveKey('logo_uri')
        ->and($body)->not->toHaveKey('client_uri');
});

it('persists and returns supported registration metadata', function (array $columns, array $expected): void {
    httpOAuthTable($columns);

    $this->post('/oauth/register', [
        'redirect_uris' => ['https://example.com/callback'],
        'logo_uri' => 'https://example.com/logo.png',
        'client_uri' => 'http://example.com',
    ]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect(array_intersect_key($body, ['logo_uri' => true, 'client_uri' => true]))->toBe($expected)
        ->and(array_intersect_key(httpOAuthRow()->toArray(), ['logo_uri' => true, 'client_uri' => true]))
        ->toBe($expected);
})->with([
    'both columns' => [
        ['logo_uri', 'client_uri'],
        ['logo_uri' => 'https://example.com/logo.png', 'client_uri' => 'http://example.com'],
    ],
    'logo only' => [
        ['logo_uri'],
        ['logo_uri' => 'https://example.com/logo.png'],
    ],
    'website only' => [
        ['client_uri'],
        ['client_uri' => 'http://example.com'],
    ],
    'neither column' => [[], []],
]);

it('omits missing or null registration metadata from the response', function (?array $metadata): void {
    $this->post('/oauth/register', array_merge(
        ['redirect_uris' => ['https://example.com/callback']],
        $metadata ?? [],
    ));

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body)->not->toHaveKey('logo_uri')
        ->and($body)->not->toHaveKey('client_uri');

    $row = httpOAuthRow();

    expect($row->get('logo_uri'))->toBeNull()
        ->and($row->get('client_uri'))->toBeNull();
})->with([
    'omitted' => [null],
    'null' => [['logo_uri' => null, 'client_uri' => null]],
]);

it('rejects invalid registration metadata before creating a client', function (string $attribute, mixed $value): void {
    $this->post('/oauth/register', [
        'redirect_uris' => ['https://example.com/callback'],
        $attribute => $value,
    ]);

    $this->assertResponseCode(400);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['error'])->toBe('invalid_client_metadata')
        ->and(httpOAuthCount())->toBe(0);
})->with(['logo_uri', 'client_uri'])->with([
    'invalid URL' => ['not-a-url'],
    'unsupported scheme' => ['ftp://example.com/logo.png'],
    'non-string' => [['https://example.com']],
    'too long' => ['https://example.com/' . str_repeat('a', 2030)],
]);

it('rejects non-string redirect URIs before creating a client', function (): void {
    $this->post('/oauth/register', [
        'redirect_uris' => [42],
    ]);

    $this->assertResponseCode(400);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['error'])->toBe('invalid_redirect_uri')
        ->and(httpOAuthCount())->toBe(0);
});

it('rejects too many or too long redirect URIs before creating a client', function (array $redirectUris): void {
    $this->post('/oauth/register', [
        'redirect_uris' => $redirectUris,
    ]);

    $this->assertResponseCode(400);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['error'])->toBe('invalid_redirect_uri')
        ->and(httpOAuthCount())->toBe(0);
})->with([
    'too many' => [array_map(fn(int $i): string => "https://example.com/callback/{$i}", range(1, 11))],
    'too long' => [['https://example.com/' . str_repeat('a', 1005)]],
]);

it('accepts up to ten redirect URIs', function (): void {
    $this->post('/oauth/register', [
        'redirect_uris' => array_map(fn(int $i): string => "https://example.com/callback/{$i}", range(1, 10)),
    ]);

    $this->assertResponseCode(201);
});

it('keeps redirect errors ahead of metadata errors', function (): void {
    $this->post('/oauth/register', [
        'redirect_uris' => ['not-a-url'],
        'logo_uri' => 'not-a-url',
    ]);

    $this->assertResponseCode(400);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body)->toBe([
        'error' => 'invalid_redirect_uri',
        'error_description' => 'redirect_uris.0 is not a valid URL.',
    ]);
});

it('describes the redirect error when an earlier rule also fails', function (): void {
    $this->post('/oauth/register', [
        'client_name' => ['not-a-name'],
        'redirect_uris' => ['not-a-url'],
    ]);

    $this->assertResponseCode(400);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body)->toBe([
        'error' => 'invalid_redirect_uri',
        'error_description' => 'redirect_uris.0 is not a valid URL.',
    ]);
});

it('falls back to the redirect host when no client name is provided', function (): void {
    $this->post('/oauth/register', [
        'redirect_uris' => ['https://example.com/callback'],
    ]);

    $this->assertResponseCode(201);

    expect(httpOAuthRow()->get('name'))->toBe('example.com');
});

it('returns invalid_client_metadata when client metadata is invalid', function (): void {
    $this->post('/oauth/register', [
        'client_name' => str_repeat('a', 256),
        'redirect_uris' => ['https://example.com/callback'],
    ]);

    $this->assertResponseCode(400);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['error'])->toBe('invalid_client_metadata');
});

it('preserves a falsy client name for oauth registration', function (): void {
    $this->post('/oauth/register', [
        'client_name' => '0',
        'redirect_uris' => ['https://example.com/callback'],
    ]);

    $this->assertResponseCode(201);

    expect(httpOAuthRow()->get('name'))->toBe('0');
});

it('falls back to the legacy name field for oauth registration', function (): void {
    $this->post('/oauth/register', [
        'name' => 'Legacy Client',
        'redirect_uris' => ['http://localhost:3000/callback'],
    ]);

    $this->assertResponseCode(201);

    expect(httpOAuthRow()->get('name'))->toBe('Legacy Client');
});

it('prefers client_name over name for oauth registration', function (): void {
    $this->post('/oauth/register', [
        'client_name' => 'Preferred Client',
        'name' => 'Legacy Client',
        'redirect_uris' => ['http://localhost:3000/callback'],
    ]);

    $this->assertResponseCode(201);

    expect(httpOAuthRow()->get('name'))->toBe('Preferred Client');
});

it('handles oauth registration with allowed domains', function (): void {
    httpOAuthConfig(['Mcp.redirect_domains' => ['http://localhost:3000/']]);

    $this->post('/oauth/register', [
        'client_name' => 'Test Client',
        'redirect_uris' => ['http://localhost:3000/callback'],
    ]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect(httpOAuthBody($body))->toMatchArray([
        'redirect_uris' => ['http://localhost:3000/callback'],
        'scope' => 'mcp:use',
        'token_endpoint_auth_method' => 'none',
    ]);
});

it('allows localhost with dynamic port when localhost is in redirect_domains', function (string $uri): void {
    httpOAuthConfig(['Mcp.redirect_domains' => ['https://example.com', 'http://localhost']]);

    $this->post('/oauth/register', [
        'client_name' => 'Test Client',
        'redirect_uris' => [$uri],
    ]);

    $this->assertResponseCode(201);
})->with([
    'localhost' => ['http://localhost:18293/callback'],
    '127.0.0.1' => ['http://127.0.0.1:29100/callback'],
    'IPv6 loopback' => ['http://[::1]:39201/callback'],
]);

it('rejects localhost with dynamic port when localhost is not in redirect_domains', function (string $uri): void {
    httpOAuthConfig(['Mcp.redirect_domains' => ['https://example.com']]);

    $this->post('/oauth/register', [
        'client_name' => 'Test Client',
        'redirect_uris' => [$uri],
    ]);

    $this->assertResponseCode(400);
})->with([
    'localhost' => ['http://localhost:18293/callback'],
    '127.0.0.1' => ['http://127.0.0.1:29100/callback'],
    'IPv6 loopback' => ['http://[::1]:39201/callback'],
]);

it('does not allow non-localhost URLs when localhost is in redirect_domains', function (): void {
    httpOAuthConfig(['Mcp.redirect_domains' => ['https://example.com', 'http://localhost']]);

    $this->post('/oauth/register', [
        'client_name' => 'Test Client',
        'redirect_uris' => ['http://evil.com:18293/callback'],
    ]);

    $this->assertResponseCode(400);
});

it('rejects redirect URIs with userinfo', function (string $uri, array $domains): void {
    httpOAuthConfig(['Mcp.redirect_domains' => $domains]);

    $this->post('/oauth/register', [
        'client_name' => 'Test Client',
        'redirect_uris' => [$uri],
    ]);

    $this->assertResponseCode(400);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['error'])->toBe('invalid_redirect_uri');
})->with([
    'localhost port userinfo' => ['http://localhost:53123@evil.example/cb', ['https://example.com', 'http://localhost']],
    '127.0.0.1 userinfo' => ['http://127.0.0.1:1@evil.example/cb', ['https://example.com', 'http://127.0.0.1']],
    'localhost userinfo' => ['http://localhost@evil.example/cb', ['https://example.com', 'http://localhost']],
    'https userinfo' => ['https://example.com@evil.example/cb', ['https://example.com']],
    'user and password' => ['https://user:pass@example.com/cb', ['*']],
]);

it('does not allow https localhost URLs via localhost redirect domain', function (): void {
    httpOAuthConfig(['Mcp.redirect_domains' => ['https://example.com', 'http://localhost']]);

    $this->post('/oauth/register', [
        'client_name' => 'Test Client',
        'redirect_uris' => ['https://localhost:18293/callback'],
    ]);

    $this->assertResponseCode(400);
});

it('allows all localhost hosts when any localhost variant is in redirect_domains', function (string $configDomain): void {
    httpOAuthConfig(['Mcp.redirect_domains' => [$configDomain]]);

    $this->post('/oauth/register', [
        'client_name' => 'Test Client',
        'redirect_uris' => ['http://localhost:18293/callback'],
    ]);

    $this->assertResponseCode(201);
})->with([
    'http://127.0.0.1' => ['http://127.0.0.1'],
    'http://[::1]' => ['http://[::1]'],
    'localhost without scheme' => ['localhost'],
]);

it('handles oauth registration with incorrect redirect domain', function (): void {
    httpOAuthConfig(['Mcp.redirect_domains' => ['http://allowed-domain.com/']]);

    $this->post('/oauth/register', [
        'client_name' => 'Test Client',
        'redirect_uris' => ['http://not-allowed.com/callback'],
    ]);

    $this->assertResponseCode(400);
});

it('accepts custom scheme redirect URIs when the scheme is configured', function (string $uri): void {
    httpOAuthConfig(['Mcp.custom_schemes' => ['cursor', 'vscode', 'claude']]);

    $this->post('/oauth/register', [
        'client_name' => 'Desktop Client',
        'redirect_uris' => [$uri],
    ]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['redirect_uris'])->toBe([$uri]);
})->with([
    'cursor scheme' => ['cursor://anysphere.cursor-mcp/oauth/callback'],
    'vscode scheme' => ['vscode://extension.mcp/callback'],
    'claude scheme' => ['claude://desktop.app/oauth/callback'],
]);

it('rejects custom scheme redirect URIs when the scheme is not configured', function (): void {
    httpOAuthConfig(['Mcp.custom_schemes' => []]);

    $this->post('/oauth/register', [
        'client_name' => 'Desktop Client',
        'redirect_uris' => ['cursor://anysphere.cursor-mcp/oauth/callback'],
    ]);

    $this->assertResponseCode(400);
});

it('rejects custom scheme redirect URIs when a different scheme is configured', function (): void {
    httpOAuthConfig(['Mcp.custom_schemes' => ['vscode']]);

    $this->post('/oauth/register', [
        'client_name' => 'Desktop Client',
        'redirect_uris' => ['cursor://anysphere.cursor-mcp/oauth/callback'],
    ]);

    $this->assertResponseCode(400);
});

it('rejects custom scheme redirect URIs with missing host', function (): void {
    httpOAuthConfig(['Mcp.custom_schemes' => ['cursor']]);

    $this->post('/oauth/register', [
        'client_name' => 'Desktop Client',
        'redirect_uris' => ['cursor:///callback'],
    ]);

    $this->assertResponseCode(400);
});

it('still allows standard http URLs when custom schemes are configured', function (): void {
    httpOAuthConfig(['Mcp.custom_schemes' => ['cursor']]);

    $this->post('/oauth/register', [
        'client_name' => 'Web Client',
        'redirect_uris' => ['http://localhost:3000/callback'],
    ]);

    $this->assertResponseCode(201);
});

it('returns json validation errors even without Accept application/json header', function (): void {
    $this->post('/oauth/register', [
        'redirect_uris' => ['not-a-valid-url'],
    ]);

    $this->assertResponseCode(400);

    expect($this->_response->getHeaderLine('Content-Type'))->toContain('application/json');

    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body)->toHaveKey('error')
        ->and($body)->toHaveKey('error_description');
});

it('persists the advertised mcp scope when clients are scope-restricted by default', function (): void {
    $client = (new ClientRepository())->createAuthorizationCodeGrantClient(
        'Scoped',
        ['http://localhost:3000/callback'],
        false,
    );
    $client->set('scopes', []);
    Tessera::clientsTable()->saveOrFail($client);

    callOAuthRegister('grantMcpScope', [$client]);

    expect(Tessera::clientsTable()->get($client->id)->get('scopes'))->toBe(['mcp:use']);
});

it('preserves scopes granted at creation when persisting the mcp scope', function (): void {
    $client = (new ClientRepository())->createAuthorizationCodeGrantClient(
        'Scoped',
        ['http://localhost:3000/callback'],
        false,
    );
    $client->set('scopes', ['custom:scope']);
    Tessera::clientsTable()->saveOrFail($client);

    callOAuthRegister('grantMcpScope', [$client]);

    expect(Tessera::clientsTable()->get($client->id)->get('scopes'))->toBe(['custom:scope', 'mcp:use']);
});

it('does not duplicate the mcp scope when it was already granted at creation', function (): void {
    $client = (new ClientRepository())->createAuthorizationCodeGrantClient(
        'Scoped',
        ['http://localhost:3000/callback'],
        false,
    );
    $client->set('scopes', ['mcp:use']);
    Tessera::clientsTable()->saveOrFail($client);

    callOAuthRegister('grantMcpScope', [$client]);

    expect(Tessera::clientsTable()->get($client->id)->get('scopes'))->toBe(['mcp:use']);
});

it('leaves clients unrestricted when the scopes value is null', function (): void {
    $client = (new ClientRepository())->createAuthorizationCodeGrantClient(
        'Scoped',
        ['http://localhost:3000/callback'],
        false,
    );

    callOAuthRegister('grantMcpScope', [$client]);

    expect(Tessera::clientsTable()->get($client->id)->get('scopes'))->toBeNull();
});

it('leaves clients unrestricted when client scopes are not enabled', function (): void {
    httpOAuthTable(['logo_uri', 'client_uri'], false);

    $client = (new ClientRepository())->createAuthorizationCodeGrantClient(
        'Scoped',
        ['http://localhost:3000/callback'],
        false,
    );

    callOAuthRegister('grantMcpScope', [$client]);

    expect(Tessera::clientsTable()->get($client->id)->has('scopes'))->toBeFalse();
});

it('handles oauth discovery with multi-segment paths', function (): void {
    httpOAuthConfig([
        'Mcp.authorization_server' => 'https://mcp.example.com',
        'Mcp.oauth.authorization_endpoint' => 'https://mcp.example.com/oauth/authorize',
        'Mcp.oauth.token_endpoint' => 'https://mcp.example.com/oauth/token',
    ]);

    $this->get('/.well-known/oauth-protected-resource/mcp/weather');

    $this->assertResponseCode(200);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect(httpOAuthBody($body))->toMatchArray([
        'resource' => 'https://mcp.example.com/mcp/weather',
        'authorization_servers' => ['https://mcp.example.com'],
        'scopes_supported' => ['mcp:use'],
    ]);

    $this->get('/.well-known/oauth-authorization-server/mcp/weather');

    $this->assertResponseCode(200);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['issuer'])->toBe('https://mcp.example.com')
        ->and($body['scopes_supported'])->toBe(['mcp:use'])
        ->and($body['response_types_supported'])->toBe(['code'])
        ->and($body['code_challenge_methods_supported'])->toBe(['S256'])
        ->and($body['grant_types_supported'])->toBe(['authorization_code', 'refresh_token']);
});

it('handles oauth discovery with single segment paths', function (): void {
    $this->get('/.well-known/oauth-protected-resource/mcp');

    $this->assertResponseCode(200);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['resource'])->toBe('https://mcp.example.com/mcp')
        ->and($body['scopes_supported'])->toBe(['mcp:use']);

    $this->get('/.well-known/oauth-authorization-server/mcp');

    $this->assertResponseCode(200);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['issuer'])->toBe('https://mcp.example.com');
});

it('handles oauth discovery with no path', function (): void {
    $this->get('/.well-known/oauth-protected-resource');

    $this->assertResponseCode(200);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['resource'])->toBe('https://mcp.example.com/')
        ->and($body['scopes_supported'])->toBe(['mcp:use']);

    $this->get('/.well-known/oauth-authorization-server');

    $this->assertResponseCode(200);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['issuer'])->toBe('https://mcp.example.com');
});

it('uses configured authorization_server for authorization_servers field', function (): void {
    httpOAuthConfig(['Mcp.authorization_server' => 'https://auth.example.com']);

    $this->get('/.well-known/oauth-protected-resource/mcp');

    $this->assertResponseCode(200);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['authorization_servers'])->toBe(['https://auth.example.com']);
});

it('uses configured authorization_server as issuer in authorization server metadata', function (): void {
    httpOAuthConfig(['Mcp.authorization_server' => 'https://auth.example.com']);

    $this->get('/.well-known/oauth-authorization-server');

    $this->assertResponseCode(200);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['issuer'])->toBe('https://auth.example.com');
});

it('registers a stateless client without storing it', function (): void {
    httpOAuthConfig(['Mcp.stateless_clients' => true]);

    $this->post('/oauth/register', [
        'client_name' => 'Test Client',
        'redirect_uris' => ['http://localhost:3000/callback'],
        'logo_uri' => 'https://example.com/logo.png',
    ]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['client_id'])->toBeString()
        ->and(str_starts_with($body['client_id'], ClientRepository::STATELESS_PREFIX))->toBeTrue()
        ->and(httpOAuthBody($body))->toMatchArray([
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'redirect_uris' => ['http://localhost:3000/callback'],
            'scope' => 'mcp:use',
            'token_endpoint_auth_method' => 'none',
            'logo_uri' => 'https://example.com/logo.png',
        ])
        ->and(httpOAuthCount())->toBe(0);

    $resolved = (new ClientRepository())->find($body['client_id']);

    expect($resolved)->not->toBeNull()
        ->and($resolved?->get('name'))->toBe('Test Client')
        ->and($resolved?->get('redirect_uris'))->toBe(['http://localhost:3000/callback'])
        ->and($resolved?->get('grant_types'))->toBe(['authorization_code', 'refresh_token'])
        ->and($resolved?->get('logo_uri'))->toBe('https://example.com/logo.png');
});

it('only passes stateless client metadata the clients table can store', function (): void {
    httpOAuthConfig(['Mcp.stateless_clients' => true]);
    httpOAuthTable(['client_uri']);

    $this->post('/oauth/register', [
        'redirect_uris' => ['https://example.com/callback'],
        'logo_uri' => 'https://example.com/logo.png',
        'client_uri' => 'https://example.com',
    ]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body)->not->toHaveKey('logo_uri')
        ->and($body['client_uri'])->toBe('https://example.com')
        ->and(httpOAuthCount())->toBe(0);

    $resolved = (new ClientRepository())->find($body['client_id']);

    expect($resolved?->get('client_uri'))->toBe('https://example.com')
        ->and($resolved?->get('logo_uri'))->toBeNull();
});

it('returns stateless redirect uris sent as an object as a list', function (): void {
    httpOAuthConfig(['Mcp.stateless_clients' => true]);

    $this->post('/oauth/register', [
        'redirect_uris' => ['primary' => 'https://example.com/callback'],
    ]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['redirect_uris'])->toBe(['https://example.com/callback'])
        ->and(httpOAuthCount())->toBe(0);

    $resolved = (new ClientRepository())->find($body['client_id']);

    expect($resolved?->get('name'))->toBe('example.com')
        ->and($resolved?->get('redirect_uris'))->toBe(['https://example.com/callback']);
});

it('falls back to stored clients when the scopes column has a default', function (): void {
    httpOAuthConfig(['Mcp.stateless_clients' => true]);
    httpOAuthTable(['logo_uri', 'client_uri'], true, true, '[]');

    $this->post('/oauth/register', [
        'redirect_uris' => ['http://localhost:3000/callback'],
    ]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect(str_starts_with($body['client_id'], ClientRepository::STATELESS_PREFIX))->toBeFalse()
        ->and(httpOAuthCount())->toBe(1);
});

it('falls back to stored clients when the clients table has no grant types column', function (): void {
    httpOAuthConfig(['Mcp.stateless_clients' => true]);
    httpOAuthTable(['logo_uri', 'client_uri'], true, false);

    $this->post('/oauth/register', [
        'redirect_uris' => ['http://localhost:3000/callback'],
    ]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect(str_starts_with($body['client_id'], ClientRepository::STATELESS_PREFIX))->toBeFalse()
        ->and(httpOAuthCount())->toBe(1);
});

it('falls back to stored clients when clients do not use uuids', function (): void {
    httpOAuthConfig(['Mcp.stateless_clients' => true]);
    Tessera::$clientUuids = false;

    try {
        $this->post('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
        ]);
    } finally {
        Tessera::$clientUuids = true;
    }

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect(str_starts_with($body['client_id'], ClientRepository::STATELESS_PREFIX))->toBeFalse()
        ->and(httpOAuthCount())->toBe(1);
});

it('falls back to stored clients when stateless clients are disabled', function (): void {
    httpOAuthConfig(['Mcp.stateless_clients' => false]);

    $this->post('/oauth/register', [
        'redirect_uris' => ['http://localhost:3000/callback'],
    ]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect(str_starts_with($body['client_id'], ClientRepository::STATELESS_PREFIX))->toBeFalse()
        ->and(httpOAuthCount())->toBe(1);
});

it('falls back to stored clients when the clients table has creation listeners', function (): void {
    httpOAuthConfig(['Mcp.stateless_clients' => true]);
    Tessera::clientsTable()->getEventManager()->on('Model.beforeSave', static fn(): null => null);

    $this->post('/oauth/register', [
        'redirect_uris' => ['http://localhost:3000/callback'],
    ]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect(str_starts_with($body['client_id'], ClientRepository::STATELESS_PREFIX))->toBeFalse()
        ->and(httpOAuthCount())->toBe(1);
});

it('uses stateless clients when only wildcard table listeners are registered', function (): void {
    httpOAuthConfig(['Mcp.stateless_clients' => true]);
    Tessera::clientsTable()->getEventManager()->on('Model.*', static fn(): null => null);

    $this->post('/oauth/register', [
        'redirect_uris' => ['http://localhost:3000/callback'],
    ]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect(str_starts_with($body['client_id'], ClientRepository::STATELESS_PREFIX))->toBeTrue()
        ->and(httpOAuthCount())->toBe(0);
});

it('registers concrete redirect URIs matching wildcard patterns', function (string $domain, string $redirect): void {
    httpOAuthConfig(['Mcp.redirect_domains' => [$domain]]);

    $this->post('/oauth/register', ['redirect_uris' => [$redirect]]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['redirect_uris'])->toBe([$redirect])
        ->and(httpOAuthRow()->get('redirect_uris'))->toBe([$redirect]);
})->with([
    'wildcard path' => [
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-*',
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-123-app_example_com',
    ],
    'wildcard host' => [
        'https://*.example.com/*',
        'https://tenant.example.com/oauth/callback',
    ],
    'wildcard host and path' => [
        'https://*.example.com/callback-*',
        'https://tenant.example.com/callback-123',
    ],
    'wildcard host without a path' => [
        'https://*.example.com',
        'https://tenant.example.com/oauth/callback',
    ],
    'wildcard path with a query' => [
        'https://*.example.com/*',
        'https://tenant.example.com/oauth/callback?state=1',
    ],
    'wildcard host in a different case' => [
        'https://*.example.com/*',
        'https://Tenant.Example.com/oauth/callback',
    ],
]);

it('rejects redirect URIs outside permitted wildcard patterns', function (string $domain, string $redirect): void {
    httpOAuthConfig(['Mcp.redirect_domains' => [$domain]]);

    $this->post('/oauth/register', ['redirect_uris' => [$redirect]]);

    $this->assertResponseCode(400);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['error'])->toBe('invalid_redirect_uri')
        ->and(httpOAuthCount())->toBe(0);
})->with([
    'different path' => [
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-*',
        'https://oauth-redirect.googleusercontent.com/r/another-project',
    ],
    'configured host suffix appears only in the path' => [
        'https://*.example.com/*',
        'https://outside.example/callback.example.com/oauth',
    ],
    'configured path suffix appears only in the query' => [
        'https://example.com/callback-*/finish',
        'https://example.com/callback-123?next=/finish',
    ],
    'dot segments escape the wildcard path' => [
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-*',
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-1/../../r/other',
    ],
    'encoded dot segments escape the wildcard path' => [
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-*',
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-1/%2e%2e%2F%2e%2e%2Fr/other',
    ],
]);

it('registers a confidential client when a secret auth method is requested', function (string $method): void {
    $this->post('/oauth/register', [
        'client_name' => 'Copilot',
        'redirect_uris' => ['http://localhost:3000/callback'],
        'token_endpoint_auth_method' => $method,
    ]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['token_endpoint_auth_method'])->toBe($method)
        ->and($body['client_secret'])->toBeString()->not->toBe('')
        ->and($body['client_secret_expires_at'])->toBe(0)
        ->and($body['grant_types'])->toBe(['authorization_code', 'refresh_token'])
        ->and($this->_response->getHeaderLine('Cache-Control'))->toContain('no-store')
        ->and(httpOAuthCount())->toBe(1);

    $row = httpOAuthRow();

    expect($row->get('secret'))->not->toBe($body['client_secret'])
        ->and($row->confidential())->toBeTrue();
})->with(['client_secret_basic', 'client_secret_post']);

it('registers a public client for none, a missing or an unsupported auth method', function (array $request): void {
    $this->post('/oauth/register', [
        'redirect_uris' => ['http://localhost:3000/callback'],
        ...$request,
    ]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['token_endpoint_auth_method'])->toBe('none')
        ->and($body)->not->toHaveKey('client_secret')
        ->and($body)->not->toHaveKey('client_secret_expires_at');
})->with([
    'none' => [['token_endpoint_auth_method' => 'none']],
    'missing' => [[]],
    'null' => [['token_endpoint_auth_method' => null]],
    'unsupported' => [['token_endpoint_auth_method' => 'private_key_jwt']],
]);

it('stores confidential clients even when stateless clients are available', function (): void {
    httpOAuthConfig(['Mcp.stateless_clients' => true]);

    $this->post('/oauth/register', [
        'redirect_uris' => ['http://localhost:3000/callback'],
        'token_endpoint_auth_method' => 'client_secret_post',
    ]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect(str_starts_with($body['client_id'], ClientRepository::STATELESS_PREFIX))->toBeFalse()
        ->and($body['client_secret'])->toBeString()->not->toBe('')
        ->and(httpOAuthCount())->toBe(1);
});

it('keeps using stateless clients for public registrations', function (): void {
    httpOAuthConfig(['Mcp.stateless_clients' => true]);

    $this->post('/oauth/register', [
        'redirect_uris' => ['http://localhost:3000/callback'],
        'token_endpoint_auth_method' => 'none',
    ]);

    $this->assertResponseCode(201);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect(str_starts_with($body['client_id'], ClientRepository::STATELESS_PREFIX))->toBeTrue()
        ->and($body)->not->toHaveKey('client_secret')
        ->and(httpOAuthCount())->toBe(0);
});

it('rejects a non-string token endpoint auth method', function (): void {
    $this->post('/oauth/register', [
        'redirect_uris' => ['http://localhost:3000/callback'],
        'token_endpoint_auth_method' => ['client_secret_post'],
    ]);

    $this->assertResponseCode(400);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['error'])->toBe('invalid_client_metadata')
        ->and(httpOAuthCount())->toBe(0);
});
