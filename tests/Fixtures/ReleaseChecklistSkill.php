<?php
declare(strict_types=1);

namespace Crustum\Mcp\Test\Fixtures;

use Crustum\Mcp\Server\Skill;

class ReleaseChecklistSkill extends Skill
{
    public function path(): string
    {
        return __DIR__ . '/Skills/release-checklist';
    }
}
