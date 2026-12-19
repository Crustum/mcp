<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Conformance\Tools;

use Crustum\JsonSchema\Contracts\JsonSchema;
use Crustum\Mcp\Request;
use Crustum\Mcp\Response;
use Crustum\Mcp\Server\Tool;

class RequestStateInputRequiredTool extends Tool
{
    protected string $name = 'test_input_required_result_request_state';

    protected string $description = 'Tests round tripping the request state';

    public function handle(Request $request): Response
    {
        $request->ask('Please confirm', fn (JsonSchema $schema): array => [
            'ok' => $schema->boolean()->required(),
        ], 'confirm');

        return Response::text('state-ok');
    }
}
