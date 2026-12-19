<?php
declare(strict_types=1);

use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Crustum\Mcp\Client\ClientManager;
use Crustum\Mcp\Client\OAuth\AuthServerDiscovery;
use Crustum\Mcp\Client\OAuth\OAuthRouteRegistrar;
use Crustum\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Crustum\Mcp\Test\Support\HttpFake;
use Crustum\Mcp\Test\TestCase\McpTestCase;

pest()->extend(McpTestCase::class)->in('TestCase', 'Feature', 'Integration', 'Unit');

uses(ConsoleIntegrationTestTrait::class)->in('Feature/Command', 'Unit/Command');

pest()->beforeEach(function (): void {
    ClientManager::setInstance(new ClientManager());
})->in('Unit/Client');

pest()->beforeEach(function (): void {
    AuthServerDiscovery::resolveHostsUsing(fn(string $host): array => ['93.184.216.34']);
})->in('Unit/Client');

pest()->afterEach(function (): void {
    AuthServerDiscovery::resolveHostsUsing(null);
})->in('Unit/Client');

pest()->afterEach(function (): void {
    HttpFake::clear();
    ClientManager::setInstance(null);
    resetMcpSession();
})->in('Unit/Client');

pest()->afterEach(function (): void {
    resetMcpRequestBuilder();
})->in('Feature');

expect()->extend('toBeOne', fn() => $this->toBe(1));

require __DIR__ . '/Support/client_helpers.php';
require __DIR__ . '/Support/server_helpers.php';
require __DIR__ . '/Support/command_helpers.php';
require __DIR__ . '/Support/bake_helpers.php';
require __DIR__ . '/Support/registrar_helpers.php';
require __DIR__ . '/Support/feature_helpers.php';
require __DIR__ . '/Support/validation_helpers.php';
require __DIR__ . '/Support/audit_helpers.php';
require __DIR__ . '/Support/oauth_table_helpers.php';

pest()->beforeEach(function (): void {
    $this->configApplication(\TestApp\Application::class, [CONFIG]);
    cleanMcpBakeArtifacts();
})->in('Feature/Command');

pest()->beforeEach(function (): void {
    $this->configApplication(\TestApp\Application::class, [CONFIG]);
    resetMcpRegistrar();
})->in('Unit/Command');

pest()->afterEach(function (): void {
    resetMcpRegistrar();
})->in('Unit/Command');

pest()->afterEach(function (): void {
    cleanMcpBakeArtifacts();
})->in('Feature/Command');

pest()->beforeEach(function (): void {
    ClientManager::setInstance(new ClientManager());
    OAuthRouteRegistrar::clearHandlers();
    resetMcpRegistrarState();
})->in('Feature/Client');

pest()->beforeEach(function (): void {
    AuthServerDiscovery::resolveHostsUsing(fn(string $host): array => ['93.184.216.34']);
})->in('Feature/Client');

pest()->afterEach(function (): void {
    AuthServerDiscovery::resolveHostsUsing(null);
})->in('Feature/Client');

pest()->afterEach(function (): void {
    HttpFake::clear();
    ClientManager::setInstance(null);
    OAuthRouteRegistrar::clearHandlers();
    resetMcpSession();
    resetMcpRegistrarState();
})->in('Feature/Client');

pest()->afterEach(function (): void {
    AddWwwAuthenticateHeader::resolveResourceMetadataUrlUsing(null);
})->in('Feature/Command', 'Unit/Server/Middleware');

class_alias(\Crustum\Mcp\Test\Support\Http::class, 'Http');
class_alias(\Crustum\Mcp\Test\Support\Session::class, 'Session');
