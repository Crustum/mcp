<?php
declare(strict_types=1);

namespace Crustum\Mcp\Command\Bake;

use Bake\Utility\TemplateRenderer;
use Crustum\Mcp\Command\Bake\Support\McpBakeCommand;
use Crustum\Mcp\Support\McpConfig;
use Crustum\Mcp\Support\Str;
use Override;

/**
 * Bake command for MCP skill classes.
 *
 * Bakes the skill class and writes the skill directory SKILL.md file.
 *
 * Usage:
 * ```
 * bin/cake bake mcp_skill ExampleSkill
 * ```
 */
class McpSkillCommand extends McpBakeCommand
{
    /**
     * Skill directory name derived from the baked class.
     *
     * @var string
     */
    protected string $skillName = '';

    /**
     * Subdirectory fragment derived from the baked name.
     *
     * @var string
     */
    protected string $skillSubdirectory = '';

    /**
     * @inheritDoc
     */
    #[Override]
    public static function defaultName(): string
    {
        return McpConfig::bake('skill');
    }

    /**
     * @inheritDoc
     */
    #[Override]
    public static function getDescription(): string
    {
        return 'Bake an MCP skill class';
    }

    /**
     * @inheritDoc
     */
    public function name(): string
    {
        return McpConfig::bakePrefix() . '_skill';
    }

    /**
     * @inheritDoc
     */
    protected function pathFragment(): string
    {
        return 'Mcp/Skills/';
    }

    /**
     * @inheritDoc
     */
    protected function namespaceSuffix(): string
    {
        if ($this->skillSubdirectory !== '') {
            return 'Mcp\\Skills\\' . str_replace('/', '\\', $this->skillSubdirectory);
        }

        return 'Mcp\\Skills';
    }

    /**
     * @inheritDoc
     */
    protected function templateName(): string
    {
        return 'skill';
    }

    /**
     * @inheritDoc
     */
    protected function typeLabel(): string
    {
        return 'skill';
    }

    /**
     * Execute the skill bake command.
     *
     * @return int|null The exit code or null for success
     */
    #[Override]
    public function execute(): ?int
    {
        $this->extractCommonProperties($this->args);
        $rawName = (string)$this->args->getArgumentAt(0);

        if ($rawName === '') {
            $this->io->error('You must provide a class name.');
            $this->io->out('Example: bin/cake ' . static::defaultName() . ' ExampleName');

            return static::CODE_ERROR;
        }

        $parts = explode('/', str_replace('\\', '/', $rawName));
        $class = array_pop($parts);
        $this->skillSubdirectory = implode('/', $parts);
        $name = $this->getNameWithoutPrefix($class);
        $this->skillName = strtolower(Str::kebab($name));

        if (strlen($this->skillName) > 64) {
            $this->io->error("The skill name [{$this->skillName}] must not be longer than 64 characters.");

            return static::CODE_ERROR;
        }

        $content = $this->getContent($name);

        if (empty($content)) {
            $this->io->warning("No generated content for '{$name}', not generating template.");

            return static::CODE_ERROR;
        }

        $this->bake($name, $content);
        $this->createSkillFile($name);

        return static::CODE_SUCCESS;
    }

    /**
     * Gets the path for output, honoring the subdirectory of the baked name.
     *
     * @return string Path to output
     */
    #[Override]
    public function getPath(): string
    {
        $path = parent::getPath();

        if ($this->skillSubdirectory !== '') {
            $path .= str_replace('/', DIRECTORY_SEPARATOR, $this->skillSubdirectory) . DIRECTORY_SEPARATOR;
        }

        return $path;
    }

    /**
     * @inheritDoc
     */
    #[Override]
    protected function templateVariables(string $name): array
    {
        return [
            'path' => 'skills/' . $this->skillName,
        ];
    }

    /**
     * Write the SKILL.md file for the baked skill.
     *
     * @param string $name Baked class name
     * @return void
     */
    protected function createSkillFile(string $name): void
    {
        $base = rtrim((string)McpConfig::read('skills_path', ROOT . DS . 'resources'), '/\\');
        $path = $base . DS . 'skills' . DS . $this->skillName . DS . 'SKILL.md';

        $forceOption = $this->args->getOption('force');
        $force = is_bool($forceOption) && $forceOption;

        if (is_file($path) && !$force) {
            $this->io->warning("Skill file [{$path}] already exists.");

            return;
        }

        $directory = dirname($path);

        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $themeOption = $this->args->getOption('theme');
        $theme = is_string($themeOption) ? $themeOption : null;
        $renderer = new TemplateRenderer($theme);
        $renderer->set('plugin', $this->plugin);
        $renderer->set([
            'name' => $this->skillName,
            'title' => Str::headline($name),
        ]);

        file_put_contents($path, $renderer->generate('Crustum/Mcp.Mcp/skill_md'));

        $this->io->success("Skill file [{$path}] created successfully.");
    }
}
