<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Methods;

use Cake\Validation\Validator;
use Crustum\Mcp\Enums\ErrorCode;
use Crustum\Mcp\Exception\JsonRpcException;
use Crustum\Mcp\Server\Contracts\Method;
use Crustum\Mcp\Server\ServerContext;
use Crustum\Mcp\Server\Skill;
use Crustum\Mcp\Transport\JsonRpcRequest;
use Crustum\Mcp\Transport\JsonRpcResponse;

/**
 * MCP skills/get method handler.
 */
class GetSkill implements Method
{
    /**
     * @inheritDoc
     */
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        $validator = new Validator();
        $validator
            ->add('uri', 'string', [
                'rule' => is_string(...),
                'message' => 'The uri field must be a string.',
            ])
            ->allowEmptyString('uri');

        $request->validate($validator);

        $uri = $request->get('uri');

        $skill = $context->skills()->filter(
            fn(Skill $skill): bool => $skill->uri() === $uri,
        )->first();

        if (!$skill instanceof Skill) {
            throw new JsonRpcException('The [uri] parameter must be the URI of a registered skill.', ErrorCode::INVALID_PARAMS->value, $request->id);
        }

        return JsonRpcResponse::result($request->id, ['skill' => $skill->toArray()]);
    }
}
