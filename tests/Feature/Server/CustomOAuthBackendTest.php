<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Event\EventManager;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;
use Cake\TestSuite\IntegrationTestTrait;
use Crustum\Tessera\Tessera;
use TestApp\Application;

uses(IntegrationTestTrait::class);

beforeEach(function (): void {
    $this->configApplication(Application::class, [CONFIG]);
    Configure::write('ORM.mapJsonTypeForSqlite', true);
    Configure::write('App.fullBaseUrl', 'https://mcp.example.com');
    customOAuthConfig();
    EventManager::instance()->off('Server.buildMiddleware');
    EventManager::instance()->on('Server.buildMiddleware', static function (): void {
        // The plugin bootstrap reloads config/mcp.php on every request,
        // wiping test Configure writes. Re-apply them after bootstrap.
        foreach (customOAuthServerConfig() as $key => $value) {
            Configure::write($key, $value);
        }
    });
    customOAuthTable();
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
function customOAuthServerConfig(?array $config = null): array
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
function customOAuthConfig(array $overrides = []): void
{
    customOAuthServerConfig(array_merge([
        'Mcp.redirect_domains' => ['*'],
        'Mcp.custom_schemes' => [],
        'Mcp.authorization_server' => 'https://auth.example.com',
        'Mcp.oauth.backend' => 'custom',
        'Mcp.oauth.scopes' => ['content:read', 'content:write'],
        'Mcp.oauth.authorization_endpoint' => 'https://auth.example.com/authorize',
        'Mcp.oauth.token_endpoint' => 'https://auth.example.com/token',
    ], $overrides));
}

/**
 * Recreate the in-memory OAuth clients table for custom backend tests.
 *
 * @return void
 */
function customOAuthTable(): void
{
    oauthTestCreateClientsTables([], true, true, null);
}

it('advertises custom scopes in authorization server metadata', function (): void {
    $this->get('/.well-known/oauth-authorization-server');

    $this->assertResponseCode(200);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['issuer'])->toBe('https://auth.example.com')
        ->and($body['authorization_endpoint'])->toBe('https://auth.example.com/authorize')
        ->and($body['token_endpoint'])->toBe('https://auth.example.com/token')
        ->and($body['scopes_supported'])->toBe(['content:read', 'content:write']);
});

it('advertises custom scopes in protected resource metadata', function (): void {
    $this->get('/.well-known/oauth-protected-resource/mcp/weather');

    $this->assertResponseCode(200);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body)->toMatchArray([
        'resource' => 'https://mcp.example.com/mcp/weather',
        'authorization_servers' => ['https://auth.example.com'],
        'scopes_supported' => ['content:read', 'content:write'],
    ]);
});

it('refuses dynamic registration on a custom backend without creating clients', function (): void {
    $this->post('/oauth/register', [
        'client_name' => 'Custom Client',
        'redirect_uris' => ['https://example.com/callback'],
    ]);

    $this->assertResponseCode(501);
    $body = json_decode((string)$this->_response->getBody(), true);

    expect($body['error'])->toBe('server_error');

    $count = Tessera::clientsTable()->find()->count();

    expect($count)->toBe(0);
});
