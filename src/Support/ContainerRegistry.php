<?php
declare(strict_types=1);

namespace Crustum\Mcp\Support;

use Cake\Container\Container;
use Cake\Container\ContainerInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Global container registry for MCP.
 *
 * Provides static access to CakePHP container for use in production
 * (set by plugin) and tests (set manually).
 */
class ContainerRegistry
{
    /**
     * Shared container instance.
     *
     * @var \Cake\Container\ContainerInterface|null
     */
    protected static ?ContainerInterface $instance = null;

    /**
     * Get the global container instance.
     *
     * @return \Cake\Container\ContainerInterface
     */
    public static function getInstance(): ContainerInterface
    {
        return static::$instance ??= new Container();
    }

    /**
     * Set the global container instance.
     *
     * @param \Cake\Container\ContainerInterface|null $instance Container instance
     * @return void
     */
    public static function setInstance(?ContainerInterface $instance): void
    {
        static::$instance = $instance;
    }

    /**
     * Resolve a class through the container, autowiring unregistered classes.
     *
     * Mirrors `Container::make()` semantics: explicit bindings win, otherwise
     * constructor dependencies are resolved recursively when they are classes
     * with resolvable dependencies or carry defaults.
     *
     * @param class-string $class Class name to resolve
     * @return object
     */
    public static function make(string $class): object
    {
        $container = static::getInstance();

        if ($container->has($class)) {
            return $container->get($class);
        }

        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();

        if (!$constructor instanceof ReflectionMethod || $constructor->getNumberOfRequiredParameters() === 0) {
            return $reflection->newInstance();
        }

        $arguments = [];

        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $arguments[] = static::make($type->getName());

                continue;
            }

            if ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();

                continue;
            }

            return $reflection->newInstance();
        }

        return $reflection->newInstanceArgs($arguments);
    }
}
