<?php
declare(strict_types=1);

use Crustum\Mcp\Test\Fixtures\AuthorizedServer;
use Crustum\Mcp\Test\Fixtures\CurrentTimeTool;
use Crustum\Mcp\Test\Fixtures\SayHiTool;
use TestApp\Auth\AuthorizationToolAuthorizer;

it('authorizes admin identities for every tool', function (): void {
    $admin = AuthorizationToolAuthorizer::identity(['id' => 1, 'role' => 'admin']);
    $authorizer = new AuthorizationToolAuthorizer();

    expect($authorizer->canCall($admin, 'say-hi-tool'))->toBeTrue()
        ->and($authorizer->canCall($admin, 'current-time-tool'))->toBeTrue()
        ->and($authorizer->canCall($admin, 'unknown-tool'))->toBeTrue();
});

it('restricts editor identities to listed tools', function (): void {
    $editor = AuthorizationToolAuthorizer::identity(['id' => 2, 'role' => 'editor']);
    $authorizer = new AuthorizationToolAuthorizer();

    expect($authorizer->canCall($editor, 'say-hi-tool'))->toBeTrue()
        ->and($authorizer->canCall($editor, 'current-time-tool'))->toBeFalse();
});

it('denies identities the authorization service does not know', function (): void {
    $authorizer = new AuthorizationToolAuthorizer();

    expect($authorizer->canCall(null, 'say-hi-tool'))->toBeFalse()
        ->and($authorizer->canCall('user-1', 'say-hi-tool'))->toBeFalse()
        ->and($authorizer->canCall(['id' => 3, 'role' => 'viewer'], 'say-hi-tool'))->toBeFalse();
});

it('dispatches admin calls through the server gate', function (): void {
    AuthorizedServer::actingAs(AuthorizationToolAuthorizer::identity(['id' => 1, 'role' => 'admin']))
        ->tool(CurrentTimeTool::class)
        ->assertOk();

    AuthorizedServer::actingAs(AuthorizationToolAuthorizer::identity(['id' => 1, 'role' => 'admin']))
        ->tools()
        ->assertRegistered(SayHiTool::class)
        ->assertRegistered(CurrentTimeTool::class);
});

it('denies editor calls for tools outside their policy', function (): void {
    AuthorizedServer::actingAs(AuthorizationToolAuthorizer::identity(['id' => 2, 'role' => 'editor']))
        ->tool(SayHiTool::class, ['name' => 'Bob'])
        ->assertOk()
        ->assertSee('Hello, Bob!');

    AuthorizedServer::actingAs(AuthorizationToolAuthorizer::identity(['id' => 2, 'role' => 'editor']))
        ->tool(CurrentTimeTool::class)
        ->assertHasErrors();

    AuthorizedServer::actingAs(AuthorizationToolAuthorizer::identity(['id' => 2, 'role' => 'editor']))
        ->tools()
        ->assertRegistered(SayHiTool::class)
        ->assertNotRegistered(CurrentTimeTool::class);
});

it('denies anonymous calls', function (): void {
    AuthorizedServer::tool(CurrentTimeTool::class)
        ->assertHasErrors();

    AuthorizedServer::tools()
        ->assertNotRegistered(CurrentTimeTool::class)
        ->assertNotRegistered(SayHiTool::class);
});
