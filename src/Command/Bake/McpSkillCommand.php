<?php
declare(strict_types=1);

namespace Crustum\Mcp\Command\Bake;

use Bake\Utility\TemplateRenderer;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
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
     * @param \Cake\Console\Arguments $args The command arguments
     * @param \Cake\Console\ConsoleIo $io The console io
     * @return int|null The exit code or null for success
     */
    #[Override]
    public function execute(Arguments $args, ConsoleIo $io): ?int
    {
        $this->extractCommonProperties($args);
        $rawName = (string)$args->getArgumentAt(0);

        if ($rawName === '') {
            $io->err('<error>You must provide a class name.</error>');
            $io->out('Example: bin/cake ' . static::defaultName() . ' ExampleName');

            return static::CODE_ERROR;
        }

        $parts = explode('/', str_replace('\\', '/', $rawName));
        $class = array_pop($parts);
        $this->skillSubdirectory = implode('/', $parts);
        $name = $this->_getName($class);
        $this->skillName = strtolower(Str::kebab($name));

        if (strlen($this->skillName) > 64) {
            $io->err("<error>The skill name [{$this->skillName}] must not be longer than 64 characters.</error>");

            return static::CODE_ERROR;
        }

        $content = $this->getContent($name, $args, $io);

        if (empty($content)) {
            $io->err("<warning>No generated content for '{$name}', not generating template.</warning>");

            return static::CODE_ERROR;
        }

        $this->bake($name, $args, $io, $content);
        $this->createSkillFile($name, $args, $io);

        return static::CODE_SUCCESS;
    }

    /**
     * Gets the path for output, honoring the subdirectory of the baked name.
     *
     * @param \Cake\Console\Arguments $args Arguments instance to read the prefix option from
     * @return string Path to output
     */
    #[Override]
    public function getPath(Arguments $args): string
    {
        $path = parent::getPath($args);

        if ($this->skillSubdirectory !== '') {
            $path .= str_replace('/', DIRECTORY_SEPARATOR, $this->skillSubdirectory) . DIRECTORY_SEPARATOR;
        }

        return $path;
    }

    /**
     * @inheritDoc
     */
    #[Override]
    protected function templateVariables(string $name, Arguments $args, ConsoleIo $io): array
    {
        return [
            'path' => 'skills/' . $this->skillName,
        ];
    }

    /**
     * Write the SKILL.md file for the baked skill.
     *
     * @param string $name Baked class name
     * @param \Cake\Console\Arguments $args CLI arguments
     * @param \Cake\Console\ConsoleIo $io Console io
     * @return void
     */
    protected function createSkillFile(string $name, Arguments $args, ConsoleIo $io): void
    {
        $base = rtrim((string)McpConfig::read('skills_path', ROOT . DS . 'resources'), '/\\');
        $path = $base . DS . 'skills' . DS . $this->skillName . DS . 'SKILL.md';

        $forceOption = $args->getOption('force');
        $force = is_bool($forceOption) && $forceOption;

        if (is_file($path) && !$force) {
            $io->out("<warning>Skill file [{$path}] already exists.</warning>");

            return;
        }

        $directory = dirname($path);

        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $themeOption = $args->getOption('theme');
        $theme = is_string($themeOption) ? $themeOption : null;
        $renderer = new TemplateRenderer($theme);
        $renderer->set('plugin', $this->plugin);
        $renderer->set([
            'name' => $this->skillName,
            'title' => Str::headline($name),
        ]);

        file_put_contents($path, $renderer->generate('Crustum/Mcp.Mcp/skill_md'));

        $io->out("<success>Skill file [{$path}] created successfully.</success>");
    }
}
