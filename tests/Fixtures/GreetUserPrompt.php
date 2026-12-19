<?php
declare(strict_types=1);

namespace Crustum\Mcp\Test\Fixtures;

use Crustum\Mcp\Response;
use Crustum\Mcp\Server\Prompt;
use Crustum\Mcp\Server\Prompts\Argument;

class GreetUserPrompt extends Prompt
{
    /**
     * @return array<int, \Crustum\Mcp\Server\Prompts\Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('name', 'The name of the user to greet.', required: true),
            new Argument('tone', 'The tone of the greeting.'),
        ];
    }

    public function handle(): Response
    {
        return Response::text('Say hello to the user.');
    }
}
