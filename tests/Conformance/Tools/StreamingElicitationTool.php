<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Conformance\Tools;

use Crustum\Mcp\Request;
use Crustum\Mcp\Response;
use Crustum\Mcp\Server\Tool;

class StreamingElicitationTool extends Tool
{
    protected string $name = 'test_streaming_elicitation';

    protected string $description = 'Tests that the response stream never carries independent requests';

    public function handle(Request $request): Response
    {
        return Response::text('Streaming elicitation tool completed.');
    }
}
