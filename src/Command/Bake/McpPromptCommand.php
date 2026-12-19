<?php
declare(strict_types=1);

namespace Crustum\Mcp\Command\Bake;

use Crustum\Mcp\Command\Bake\Support\McpBakeCommand;
use Crustum\Mcp\Support\McpConfig;
use Override;

/**
 * Bake command for MCP prompt classes.
 *
 * Usage:
 * ```
 * bin/cake bake mcp_prompt ExamplePrompt
 * ```
 */
class McpPromptCommand extends McpBakeCommand
{
    /**
     * @inheritDoc
     */
    #[Override]
    public static function defaultName(): string
    {
        return McpConfig::bake('prompt');
    }

    /**
     * @inheritDoc
     */
    #[Override]
    public static function getDescription(): string
    {
        return 'Bake an MCP prompt class';
    }

    /**
     * @inheritDoc
     */
    public function name(): string
    {
        return McpConfig::bakePrefix() . '_prompt';
    }

    /**
     * @inheritDoc
     */
    protected function pathFragment(): string
    {
        return 'Mcp/Prompts/';
    }

    /**
     * @inheritDoc
     */
    protected function namespaceSuffix(): string
    {
        return 'Mcp\\Prompts';
    }

    /**
     * @inheritDoc
     */
    protected function templateName(): string
    {
        return 'prompt';
    }

    /**
     * @inheritDoc
     */
    protected function typeLabel(): string
    {
        return 'prompt';
    }
}
