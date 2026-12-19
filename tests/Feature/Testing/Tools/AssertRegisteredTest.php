<?php
declare(strict_types=1);

use Crustum\Mcp\Server;
use Crustum\Mcp\Server\Tool;
use Crustum\Mcp\Test\Fixtures\ExampleServer;
use Crustum\Mcp\Test\Fixtures\SayHiTool;
use Crustum\Mcp\Test\Fixtures\UriTemplateUserFileResource;

class DiagnosticsRepository
{
}

class EngineDiagnosticTool extends Tool
{
    protected string $name = 'garage/engine-diagnostics';

    public function __construct(protected DiagnosticsRepository $diagnostics)
    {
    }

    public function handle(): string
    {
        return 'Diagnostics complete.';
    }
}

class BrakeInspectionTool extends Tool
{
    protected string $name = 'garage/brake-inspection';

    public function __construct(protected DiagnosticsRepository $diagnostics)
    {
    }

    public function handle(): string
    {
        return 'Brakes inspected.';
    }
}

class GarageListToolsServer extends Server
{
    protected array $tools = [
        SayHiTool::class,
        EngineDiagnosticTool::class,
    ];
}

it('asserts registered tools', function (): void {
    ExampleServer::tools()
        ->assertRegistered([SayHiTool::class]);
});

it('asserts registered tools by class name string', function (): void {
    ExampleServer::tools()
        ->assertRegistered(SayHiTool::class);
});

it('fails when tool is not registered', function (): void {
    ExampleServer::tools()
        ->assertRegistered(UriTemplateUserFileResource::class);
})->throws(\PHPUnit\Framework\AssertionFailedError::class);

it('resolves tools with constructor dependencies when asserting they are registered', function (): void {
    GarageListToolsServer::tools()->assertRegistered(EngineDiagnosticTool::class);
});

it('resolves tools with constructor dependencies when asserting they are not registered', function (): void {
    GarageListToolsServer::tools()->assertNotRegistered(BrakeInspectionTool::class);
});
