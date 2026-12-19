<?php
declare(strict_types=1);

namespace Crustum\Mcp\Test\Fixtures;

use Crustum\Mcp\Server;

class MirroredHeaderServer extends Server
{
    public array $tools = [
        MirroredHeaderTool::class,
    ];
}
