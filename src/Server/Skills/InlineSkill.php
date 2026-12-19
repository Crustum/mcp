<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server\Skills;

use Crustum\Mcp\Server\Skill;
use InvalidArgumentException;
use Stringable;
use Symfony\Component\Yaml\Yaml;

/**
 * MCP skill defined from in-memory contents.
 */
class InlineSkill extends Skill
{
    /**
     * @param array<string, \Stringable|string> $files Skill files keyed by path
     */
    public function __construct(
        public readonly string $name,
        public readonly Stringable|string $description,
        public readonly Stringable|string $instructions,
        public readonly array $files = [],
    ) {
    }

    /**
     * Get the skill path used for URI and directory guards.
     *
     * @return string
     */
    public function path(): string
    {
        return $this->name;
    }

    /**
     * List the skill files from in-memory contents.
     *
     * @return list<string>
     */
    public function files(): array
    {
        $contents = $this->contents();

        if (count($contents) > self::MAX_FILES || array_sum(array_map(strlen(...), $contents)) > self::MAX_SIZE) {
            throw new InvalidArgumentException(sprintf('The skill [%s] must not contain more than %d files or %d MiB.', $this->name, self::MAX_FILES, self::MAX_SIZE / 1_048_576));
        }

        $files = array_map(strval(...), array_keys($contents));

        sort($files);

        return $files;
    }

    /**
     * Read a skill file from in-memory contents.
     *
     * @param string $file File path relative to the skill directory
     * @return string
     */
    public function read(string $file): string
    {
        return $this->contents()[$file] ?? throw new InvalidArgumentException("The skill file [{$file}] is not readable.");
    }

    /**
     * Build the in-memory skill contents including SKILL.md.
     *
     * @return array<string, string>
     */
    protected function contents(): array
    {
        $frontmatter = Yaml::dump(['name' => $this->name, 'description' => (string)$this->description]);

        return [
            ...array_map(strval(...), $this->files),
            'SKILL.md' => "---\n{$frontmatter}---\n\n{$this->instructions}\n",
        ];
    }
}
