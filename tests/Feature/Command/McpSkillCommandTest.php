<?php
declare(strict_types=1);

use Cake\Command\Command;
use Cake\Routing\Router;
use Crustum\Mcp\Support\McpConfig;
use TestApp\Application;

beforeEach(function (): void {
    McpConfig::write('skills_path', TMP . 'skills-test');
});

afterEach(function (): void {
    removeDirectoryTree(TMP . 'skills-test');
    McpConfig::delete('skills_path');
});

it('can create a skill class and a SKILL.md file', function (string $name, string $class, string $directory): void {
    $this->setAppNamespace('TestApp');
    $this->configApplication(Application::class, [CONFIG]);
    Router::reload();
    $this->loadPlugins([
        // 'Bake',
    ]);

    $this->exec('bake mcp_skill ' . $name);

    $this->assertExitCode(Command::CODE_SUCCESS);
    expect(mcpBakeClassPath($class))->toBeFile();
    expect(file_get_contents(mcpBakeClassPath($class)))->toContain("return '{$directory}';");

    $skillFile = TMP . 'skills-test' . DS . str_replace('/', DS, $directory) . DS . 'SKILL.md';

    expect($skillFile)->toBeFile();
    expect(file_get_contents($skillFile))->toStartWith("---\nname: " . basename($directory) . "\n");
})->with([
    ['ReleaseChecklist', 'Skills/ReleaseChecklist.php', 'skills/release-checklist'],
    ['Billing/Refunds', 'Skills/Billing/Refunds.php', 'skills/refunds'],
    ['Release_Checklist', 'Skills/Release_Checklist.php', 'skills/release-checklist'],
]);

it('keeps an existing SKILL.md unless forced', function (): void {
    $this->setAppNamespace('TestApp');
    $this->configApplication(Application::class, [CONFIG]);
    Router::reload();
    $this->loadPlugins([
        // 'Bake',
    ]);

    $this->exec('bake mcp_skill ReleaseChecklist');
    $this->assertExitCode(Command::CODE_SUCCESS);

    $skillFile = TMP . 'skills-test' . DS . 'skills' . DS . 'release-checklist' . DS . 'SKILL.md';
    file_put_contents($skillFile, 'edited');

    unlink(mcpBakeClassPath('Skills/ReleaseChecklist.php'));

    $this->exec('bake mcp_skill ReleaseChecklist');
    $this->assertExitCode(Command::CODE_SUCCESS);

    expect(file_get_contents($skillFile))->toBe('edited')
        ->and(mcpBakeClassPath('Skills/ReleaseChecklist.php'))->toBeFile();

    $this->exec('bake mcp_skill ReleaseChecklist --force');
    $this->assertExitCode(Command::CODE_SUCCESS);

    expect(file_get_contents($skillFile))->not->toBe('edited');
});

it('fails when the skill name is longer than 64 characters', function (): void {
    $this->setAppNamespace('TestApp');
    $this->configApplication(Application::class, [CONFIG]);
    Router::reload();
    $this->loadPlugins([
        // 'Bake',
    ]);

    $this->exec('bake mcp_skill ' . str_repeat('a', 65));

    $this->assertExitCode(Command::CODE_ERROR);
    $this->assertErrorContains('must not be longer than 64 characters');
});

it('has bake templates available from the plugin', function (): void {
    expect(mcpBakeTemplatePath('skill'))->toBeFile();
    expect(mcpBakeTemplatePath('skill_md'))->toBeFile();
});
