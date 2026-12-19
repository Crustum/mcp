<?php
declare(strict_types=1);

namespace Crustum\Mcp\Test\Fixtures;

use Crustum\Mcp\Server;

class SkillsServer extends ExampleServer
{
    public array $skills = [
        ReleaseChecklistSkill::class,
    ];
}
