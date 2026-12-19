<?php
declare(strict_types=1);

use Cake\Console\CommandCollection;
use Cake\Core\Configure;
use Crustum\Mcp\McpPlugin;
use Crustum\Mcp\Support\McpConfig;

beforeEach(function (): void {
    McpConfig::reset();
    Configure::delete('Mcp');
    Configure::delete('McpCrustum');
});

afterEach(function (): void {
    McpConfig::reset();
    Configure::delete('Mcp');
    Configure::delete('McpCrustum');
});

it('keeps backward compatible defaults', function (): void {
    expect(McpConfig::root())->toBe('Mcp')
        ->and(McpConfig::command('start'))->toBe('mcp start')
        ->and(McpConfig::command('inspector'))->toBe('mcp inspector')
        ->and(McpConfig::bake('tool'))->toBe('bake mcp_tool')
        ->and(McpConfig::bake('app_resource'))->toBe('bake mcp_app_resource')
        ->and(McpConfig::fileName())->toBe('mcp.php');
});

it('isolates reads and writes under a custom root', function (): void {
    McpConfig::init('McpCrustum');

    McpConfig::write('local', ['weather' => 'App\\Mcp\\Servers\\WeatherServer']);

    expect(McpConfig::read('local'))->toBe(['weather' => 'App\\Mcp\\Servers\\WeatherServer'])
        ->and(Configure::check('Mcp.local'))->toBeFalse()
        ->and(Configure::read('McpCrustum.local'))->toBe(['weather' => 'App\\Mcp\\Servers\\WeatherServer']);
});

it('builds custom command names from prefixes', function (): void {
    McpConfig::init('McpCrustum', 'mcp-crustum', 'crustum_mcp');

    expect(McpConfig::command('start'))->toBe('mcp-crustum start')
        ->and(McpConfig::bake('tool'))->toBe('bake crustum_mcp_tool')
        ->and(McpConfig::fileName())->toBe('mcp_crustum.php');
});

it('registers default command names on the plugin console', function (): void {
    $plugin = new McpPlugin(['path' => dirname(__DIR__, 3) . DS]);
    $commands = $plugin->console(new CommandCollection([]));

    expect($commands->has('mcp start'))->toBeTrue()
        ->and($commands->has('mcp inspector'))->toBeTrue()
        ->and($commands->has('bake mcp_tool'))->toBeTrue();
});

it('registers prefixed command names on the plugin console', function (): void {
    $plugin = new McpPlugin([
        'path' => dirname(__DIR__, 3) . DS,
        'configKey' => 'McpCrustum',
        'commandPrefix' => 'mcp-crustum',
        'bakePrefix' => 'crustum_mcp',
    ]);
    $commands = $plugin->console(new CommandCollection([]));

    expect($commands->has('mcp-crustum start'))->toBeTrue()
        ->and($commands->has('mcp-crustum inspector'))->toBeTrue()
        ->and($commands->has('bake crustum_mcp_tool'))->toBeTrue()
        ->and($commands->has('mcp start'))->toBeFalse();

    McpConfig::reset();
});
