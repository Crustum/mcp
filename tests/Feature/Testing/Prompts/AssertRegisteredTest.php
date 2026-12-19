<?php
declare(strict_types=1);

use Crustum\Mcp\Server;
use Crustum\Mcp\Server\Prompt;
use Crustum\Mcp\Test\Fixtures\TellMeHiPrompt;
use Crustum\Mcp\Test\Fixtures\SayHiTool;

class ServiceHistoryRepository
{
}

class EngineDiagnosticPrompt extends Prompt
{
    protected string $name = 'garage/engine-diagnostics';

    public function __construct(protected ServiceHistoryRepository $history)
    {
    }

    public function handle(): string
    {
        return 'Diagnostics complete.';
    }
}

class PromptTestServer extends Server
{
    protected array $prompts = [
        TellMeHiPrompt::class,
        EngineDiagnosticPrompt::class,
    ];
}

it('asserts registered prompts', function (): void {
    PromptTestServer::prompts()
        ->assertRegistered([TellMeHiPrompt::class]);
});

it('asserts registered prompts by class name string', function (): void {
    PromptTestServer::prompts()
        ->assertRegistered(TellMeHiPrompt::class);
});

it('fails when prompt is not registered', function (): void {
    PromptTestServer::prompts()
        ->assertRegistered(SayHiTool::class);
})->throws(\PHPUnit\Framework\AssertionFailedError::class);

it('resolves prompts with constructor dependencies when asserting they are registered', function (): void {
    PromptTestServer::prompts()->assertRegistered(EngineDiagnosticPrompt::class);
});
