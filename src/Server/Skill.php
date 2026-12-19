<?php
declare(strict_types=1);

namespace Crustum\Mcp\Server;

use Cake\Validation\Validator;
use Crustum\Mcp\Contracts\Arrayable;
use Crustum\Mcp\Exception\ValidationException;
use Crustum\Mcp\Server\Attributes\Uri;
use Crustum\Mcp\Server\Skills\InlineSkill;
use Crustum\Mcp\Server\Skills\SkillResource;
use Crustum\Mcp\Server\Trait\ReadsAttributesTrait;
use Crustum\Mcp\Support\ContainerRegistry;
use Crustum\Mcp\Support\McpConfig;
use Crustum\Mcp\Support\ValidationMessages;
use DateTimeInterface;
use InvalidArgumentException;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Stringable;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Base MCP skill primitive backed by a skill directory.
 *
 * @implements \Crustum\Mcp\Contracts\Arrayable<string, mixed>
 */
abstract class Skill implements Arrayable
{
    use ReadsAttributesTrait;

    /**
     * Maximum number of files a skill may contain.
     */
    public const MAX_FILES = 512;

    /**
     * Maximum total size of skill files in bytes.
     */
    public const MAX_SIZE = 16_777_216;

    /**
     * Create a skill from its contents instead of a folder.
     *
     * @param array<string, \Stringable|string> $files Skill files keyed by path
     * @return \Crustum\Mcp\Server\Skills\InlineSkill
     */
    public static function make(string $name, Stringable|string $description, Stringable|string $instructions, array $files = []): InlineSkill
    {
        return new InlineSkill($name, $description, $instructions, $files);
    }

    /**
     * Parsed frontmatter cache.
     *
     * @var array<string, mixed>|null
     */
    private ?array $frontmatter = null;

    /**
     * Get the skill directory path.
     *
     * Absolute paths are used as-is; relative paths resolve from the
     * configured skills base directory.
     *
     * @return string
     */
    abstract public function path(): string;

    /**
     * Get the resolved skill directory.
     *
     * @return string
     */
    public function directory(): string
    {
        $path = rtrim($this->path(), '/\\');

        if (str_starts_with($path, '/') || preg_match('~\A[a-z]:[\\\\/]~i', $path) === 1) {
            return $path;
        }

        $base = (string)McpConfig::read('skills_path', ROOT . DS . 'resources');

        return rtrim($base, '/\\') . DS . str_replace(['/', '\\'], DS, $path);
    }

    /**
     * Get the skill URI derived from its frontmatter.
     *
     * @return string
     */
    public function uri(): string
    {
        return $this->uriFor($this->frontmatter());
    }

    /**
     * Determine whether the skill should be registered.
     *
     * @return bool
     */
    public function eligibleForRegistration(): bool
    {
        if (method_exists($this, 'shouldRegister')) {
            $invoker = ContainerRegistry::getInstance()->get(ContainerInvoker::class);

            return (bool)$invoker->call([$this, 'shouldRegister']);
        }

        return true;
    }

    /**
     * Get the parsed SKILL.md frontmatter.
     *
     * @return array<string, mixed>&array{name: string, description: string}
     */
    public function frontmatter(): array
    {
        return $this->frontmatter ??= $this->parse($this->read('SKILL.md'));
    }

    /**
     * List the skill files relative to the skill directory.
     *
     * @return list<string>
     */
    public function files(): array
    {
        $directory = $this->directory();

        if (!is_dir($directory)) {
            throw new InvalidArgumentException("The skill directory [{$directory}] does not exist.");
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            fn(SplFileInfo $file): bool => !str_starts_with($file->getFilename(), '.') && !$file->isLink(),
        ));

        $files = [];
        $size = 0;

        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile()) {
                continue;
            }

            $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($directory) + 1));
            $size += $file->getSize();

            if (count($files) > self::MAX_FILES || $size > self::MAX_SIZE) {
                throw new InvalidArgumentException(sprintf(
                    'The skill [%s] must not contain more than %d files or %d MiB.',
                    $directory,
                    self::MAX_FILES,
                    self::MAX_SIZE / 1_048_576,
                ));
            }
        }

        sort($files);

        return $files;
    }

    /**
     * Read a skill file, jailed to the skill directory.
     *
     * @param string $file File path relative to the skill directory
     * @return string
     */
    public function read(string $file): string
    {
        $directory = realpath($this->directory());
        $path = realpath($this->directory() . DIRECTORY_SEPARATOR . $file);

        if (
            $directory === false
            || $path === false
            || !str_starts_with($path, $directory . DIRECTORY_SEPARATOR)
            || !is_file($path)
            || filesize($path) > self::MAX_SIZE
        ) {
            throw new InvalidArgumentException("The skill file [{$file}] is not readable.");
        }

        return (string)file_get_contents($path);
    }

    /**
     * Build a resource for a skill file.
     *
     * @param string $file File path relative to the skill directory
     * @return \Crustum\Mcp\Server\Skills\SkillResource
     */
    public function resource(string $file): SkillResource
    {
        return $this->makeResource($this->frontmatter(), $file);
    }

    /**
     * Build a resource for a skill URI when it belongs to this skill.
     *
     * @param string $uri Resource URI
     * @return \Crustum\Mcp\Server\Skills\SkillResource|null
     */
    public function resourceFor(string $uri): ?SkillResource
    {
        $frontmatter = $this->frontmatter();
        $base = rawurldecode($this->fileUri($this->uriFor($frontmatter), ''));
        $uri = rawurldecode($uri);

        if (!str_starts_with($uri, $base)) {
            return null;
        }

        $file = substr($uri, strlen($base));

        return in_array($file, $this->files(), true) ? $this->makeResource($frontmatter, $file) : null;
    }

    /**
     * Convert the skill to its manifest array.
     *
     * @return array{uri: string, frontmatter: array<string, mixed>, resources: list<array{uri: string, digest: string, size: int}>}
     */
    public function toArray(): array
    {
        $contents = $this->read('SKILL.md');
        $frontmatter = $this->frontmatter();
        $uri = $this->uriFor($frontmatter);

        return [
            'uri' => $uri,
            'frontmatter' => $frontmatter,
            'resources' => array_map(function (string $file) use ($contents, $uri): array {
                $bytes = $file === 'SKILL.md' ? $contents : $this->read($file);

                return [
                    'uri' => $this->fileUri($uri, $file),
                    'digest' => 'sha256:' . hash('sha256', $bytes),
                    'size' => strlen($bytes),
                ];
            }, $this->files()),
        ];
    }

    /**
     * Parse and validate SKILL.md contents into frontmatter.
     *
     * @param string $contents SKILL.md contents
     * @return array<string, mixed>&array{name: string, description: string}
     */
    protected function parse(string $contents): array
    {
        if (preg_match('/\A(?:\xEF\xBB\xBF)?---\R(.*?)\R---(?:\R|\z)/s', $contents, $matches) !== 1) {
            throw $this->invalidFrontmatter('The SKILL.md file must start with a YAML frontmatter block.');
        }

        try {
            $frontmatter = Yaml::parse($matches[1], Yaml::PARSE_DATETIME | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (ParseException $parseException) {
            throw $this->invalidFrontmatter($parseException->getMessage(), $parseException);
        }

        if (!is_array($frontmatter)) {
            throw $this->invalidFrontmatter('The frontmatter must be a YAML mapping.');
        }

        $frontmatter = $this->normalize($frontmatter);

        $validator = new Validator();
        $validator
            ->requirePresence('name', true, 'The name field is required.')
            ->notEmptyString('name', 'The name field is required.')
            ->add('name', 'string', [
                'rule' => is_string(...),
                'message' => 'The name field must be a string.',
            ])
            ->add('name', 'maxLength', [
                'rule' => ['maxLength', 64],
                'message' => 'The name field must not be greater than 64 characters.',
            ])
            ->add('name', 'format', [
                'rule' => ['custom', '/\A[\p{Ll}\p{Lo}\p{N}]+(?:-[\p{Ll}\p{Lo}\p{N}]+)*\z/u'],
                'message' => 'The name field format is invalid.',
            ])
            ->requirePresence('description', true, 'The description field is required.')
            ->notEmptyString('description', 'The description field is required.')
            ->add('description', 'string', [
                'rule' => is_string(...),
                'message' => 'The description field must be a string.',
            ])
            ->add('description', 'maxLength', [
                'rule' => ['maxLength', 1024],
                'message' => 'The description field must not be greater than 1024 characters.',
            ])
            ->allowEmptyString('compatibility')
            ->add('compatibility', 'string', [
                'rule' => is_string(...),
                'message' => 'The compatibility field must be a string.',
            ])
            ->add('compatibility', 'maxLength', [
                'rule' => ['maxLength', 500],
                'message' => 'The compatibility field must not be greater than 500 characters.',
            ])
            ->allowEmptyArray('metadata')
            ->add('metadata', 'array', [
                'rule' => is_array(...),
                'message' => 'The metadata field must be an array.',
            ])
            ->add('metadata', 'valuesAreStrings', [
                'rule' => function (mixed $value): bool|string {
                    if (!is_array($value)) {
                        return true;
                    }

                    foreach ($value as $key => $item) {
                        if (!is_string($item)) {
                            return "The metadata.{$key} field must be a string.";
                        }
                    }

                    return true;
                },
                'message' => 'The metadata field is invalid.',
            ]);

        try {
            ValidationMessages::validate($frontmatter, $validator);
        } catch (ValidationException $validationException) {
            throw $this->invalidFrontmatter(ValidationMessages::from($validationException));
        }

        if ($frontmatter['name'] !== basename($this->directory())) {
            throw new InvalidArgumentException("The skill name [{$frontmatter['name']}] must match its directory [{$this->directory()}].");
        }

        /** @var array<string, mixed>&array{name: string, description: string} $frontmatter */
        return $frontmatter;
    }

    /**
     * Normalize parsed YAML values (dates keep their written shape).
     *
     * @param mixed $value Parsed value
     * @return mixed
     */
    protected function normalize(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('H:i:s') === '00:00:00' && $value->getOffset() === 0
                ? $value->format('Y-m-d')
                : $value->format(DateTimeInterface::ATOM);
        }

        return is_array($value) ? array_map($this->normalize(...), $value) : $value;
    }

    /**
     * Resolve the skill URI, honoring the Uri attribute override.
     *
     * @param array{name: string} $frontmatter Parsed frontmatter
     * @return string
     */
    protected function uriFor(array $frontmatter): string
    {
        $uri = $this->resolveAttribute(Uri::class)->value ?? 'skill://' . rawurlencode($frontmatter['name']) . '/SKILL.md';

        if (!str_ends_with($uri, '/SKILL.md') || rawurldecode(basename(substr($uri, 0, -strlen('/SKILL.md')))) !== $frontmatter['name']) {
            throw new InvalidArgumentException("The skill URI [{$uri}] must end with [/{$frontmatter['name']}/SKILL.md].");
        }

        return $uri;
    }

    /**
     * Build a file URI under the skill URI.
     *
     * @param string $uri Skill URI
     * @param string $file File path relative to the skill directory
     * @return string
     */
    protected function fileUri(string $uri, string $file): string
    {
        return substr($uri, 0, -strlen('SKILL.md')) . implode('/', array_map(rawurlencode(...), explode('/', $file)));
    }

    /**
     * Build a resource for a validated skill file.
     *
     * @param array{name: string, description: string} $frontmatter Parsed frontmatter
     * @param string $file File path relative to the skill directory
     * @return \Crustum\Mcp\Server\Skills\SkillResource
     */
    protected function makeResource(array $frontmatter, string $file): SkillResource
    {
        $name = $frontmatter['name'];
        $uri = $this->fileUri($this->uriFor($frontmatter), $file);

        return $file === 'SKILL.md'
            ? new SkillResource($this, $file, $uri, $name, $name, $frontmatter['description'])
            : new SkillResource($this, $file, $uri, $file, $file, "The [{$file}] file of the [{$name}] skill.");
    }

    /**
     * Build an invalid-frontmatter exception.
     *
     * @param string $reason Failure reason
     * @param \Throwable|null $previous Previous exception
     * @return \InvalidArgumentException
     */
    protected function invalidFrontmatter(string $reason, ?Throwable $previous = null): InvalidArgumentException
    {
        return new InvalidArgumentException(
            "The skill [{$this->directory()}] has an invalid SKILL.md frontmatter: {$reason}",
            previous: $previous,
        );
    }
}
