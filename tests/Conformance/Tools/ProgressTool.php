<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Conformance\Tools;

use Crustum\Mcp\Request;
use Crustum\Mcp\Response;
use Crustum\Mcp\Server\Tool;
use Generator;

/**
 * Conformance tool that reports progress notifications.
 */
class ProgressTool extends Tool
{
    protected string $name = 'test_tool_with_progress';

    protected string $description = 'Tests that a tool reports progress notifications';

    /**
     * @inheritDoc
     */
    public function handle(Request $request): Generator
    {
        yield Response::progress(0, total: 100);

        usleep(50_000);

        yield Response::progress(50, total: 100);

        usleep(50_000);

        yield Response::progress(100, total: 100);

        yield Response::text('Progress tool completed.');
    }
}
