<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Methods;

use Cake\Validation\Validator;
use Crustum\Mcp\Server\Contracts\Method;
use Crustum\Mcp\Server\Pagination\CursorPaginator;
use Crustum\Mcp\Server\ServerContext;
use Crustum\Mcp\Transport\JsonRpcRequest;
use Crustum\Mcp\Transport\JsonRpcResponse;

/**
 * MCP resources/templates/list method handler.
 */
class ListResourceTemplates implements Method
{
    /**
     * @inheritDoc
     */
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        $validator = new Validator();
        $validator
            ->add('cursor', 'string', [
                'rule' => is_string(...),
                'message' => 'The cursor field must be a string.',
            ])
            ->allowEmptyString('cursor')
            ->add('per_page', 'strictInteger', [
                'rule' => is_int(...),
                'message' => 'The per page field must be an integer.',
            ])
            ->greaterThanOrEqual('per_page', 1, 'The per page field must be at least 1.')
            ->allowEmptyString('per_page');

        $request->validate($validator);

        $paginator = new CursorPaginator(
            items: $context->resourceTemplates(),
            perPage: $context->perPage($request->get('per_page')),
            cursor: $request->cursor(),
        );

        return JsonRpcResponse::result($request->id, $paginator->paginate('resourceTemplates'));
    }
}
