<?php
declare(strict_types=1);

namespace Crustum\Mcp\Test\Fixtures;

use Crustum\JsonSchema\Contracts\JsonSchema;
use Crustum\Mcp\Request;
use Crustum\Mcp\Response;
use Crustum\Mcp\Server\Attributes\AuditLog;
use Crustum\Mcp\Server\Tool;

/**
 * Test tool excluded from audit records.
 */
#[AuditLog(enabled: false)]
class QuietTool extends Tool
{
    /**
     * @var string
     */
    protected string $name = 'quiet-tool';

    /**
     * @inheritDoc
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'message' => $schema->string(),
        ];
    }

    /**
     * @inheritDoc
     */
    public function handle(Request $request): Response
    {
        return Response::text('quiet:' . $request->get('message'));
    }
}
