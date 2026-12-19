<?php
declare(strict_types=1);

namespace Crustum\Mcp\Command\Bake;

use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Crustum\Mcp\Command\Bake\Support\McpBakeCommand;
use Crustum\Mcp\Support\McpConfig;
use Crustum\Mcp\Support\Str;
use Override;

/**
 * Bake command for MCP tool classes.
 *
 * Usage:
 * ```
 * bin/cake bake mcp_tool ExampleTool
 * ```
 */
class McpToolCommand extends McpBakeCommand
{
    /**
     * @inheritDoc
     */
    #[Override]
    public static function defaultName(): string
    {
        return McpConfig::bake('tool');
    }

    /**
     * @inheritDoc
     */
    #[Override]
    public static function getDescription(): string
    {
        return 'Bake an MCP tool class';
    }

    /**
     * @inheritDoc
     */
    public function name(): string
    {
        return McpConfig::bakePrefix() . '_tool';
    }

    /**
     * @inheritDoc
     */
    protected function pathFragment(): string
    {
        return 'Mcp/Tools/';
    }

    /**
     * @inheritDoc
     */
    protected function namespaceSuffix(): string
    {
        return 'Mcp\\Tools';
    }

    /**
     * @inheritDoc
     */
    protected function templateName(): string
    {
        return 'tool';
    }

    /**
     * @inheritDoc
     */
    protected function typeLabel(): string
    {
        return 'tool';
    }

    /**
     * @inheritDoc
     */
    #[Override]
    protected function templateVariables(string $name, Arguments $args, ConsoleIo $io): array
    {
        return [
            'title' => Str::headline($name),
        ];
    }
}
