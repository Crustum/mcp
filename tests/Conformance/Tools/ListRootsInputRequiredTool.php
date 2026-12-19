<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Conformance\Tools;

use Crustum\Mcp\Exception\InputRequiredException;
use Crustum\Mcp\Request;
use Crustum\Mcp\Response;
use Crustum\Mcp\Server\Tool;

class ListRootsInputRequiredTool extends Tool
{
    protected string $name = 'test_input_required_result_list_roots';

    protected string $description = 'Tests requesting the client roots through an input required result';

    public function handle(Request $request): Response
    {
        $responses = $request->inputResponses();

        if (!isset($responses['roots'])) {
            throw new InputRequiredException([
                'roots' => [
                    'method' => 'roots/list',
                    'params' => [],
                ],
            ], $responses);
        }

        return Response::text('Roots received.');
    }
}
