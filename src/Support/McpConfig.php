<?php
declare(strict_types=1);

namespace Crustum\Mcp\Support;

use Cake\Core\Configure;

/**
 * Isolated configuration access for the Mcp plugin.
 *
 * The Configure root defaults to `Mcp` for backward compatibility and can be
 * moved to a custom key (for example `McpCrustum`) when this plugin must live
 * next to another MCP stack in the same application. Command and bake prefixes
 * are customizable for the same reason; defaults keep every command name
 * exactly as before.
 */
final class McpConfig
{
    /**
     * Default Configure root.
     */
    public const string DEFAULT_ROOT = 'Mcp';

    /**
     * Default console command prefix (`mcp start`).
     */
    public const string DEFAULT_COMMAND_PREFIX = 'mcp';

    /**
     * Default bake prefix (`bake mcp_tool`).
     */
    public const string DEFAULT_BAKE_PREFIX = 'mcp';

    /**
     * Active Configure root.
     *
     * @var string
     */
    private static string $root = self::DEFAULT_ROOT;

    /**
     * Active console command prefix.
     *
     * @var string
     */
    private static string $commandPrefix = self::DEFAULT_COMMAND_PREFIX;

    /**
     * Active bake prefix.
     *
     * @var string
     */
    private static string $bakePrefix = self::DEFAULT_BAKE_PREFIX;

    /**
     * Whether prefixes were set explicitly via init options.
     *
     * @var bool
     */
    private static bool $commandPrefixLocked = false;

    /**
     * @var bool
     */
    private static bool $bakePrefixLocked = false;

    /**
     * Configure the active root and prefixes.
     *
     * Null arguments leave the current value untouched so callers can set a
     * single option without resetting the others.
     *
     * @param string|null $root Configure root, for example `McpCrustum`
     * @param string|null $commandPrefix Console prefix, for example `mcp-crustum`
     * @param string|null $bakePrefix Bake prefix, for example `crustum_mcp`
     * @return void
     */
    public static function init(?string $root = null, ?string $commandPrefix = null, ?string $bakePrefix = null): void
    {
        if ($root !== null && trim($root) !== '') {
            self::$root = trim($root);
        }

        if ($commandPrefix !== null && trim($commandPrefix) !== '') {
            self::$commandPrefix = trim($commandPrefix);
            self::$commandPrefixLocked = true;
        }

        if ($bakePrefix !== null && trim($bakePrefix) !== '') {
            self::$bakePrefix = trim($bakePrefix);
            self::$bakePrefixLocked = true;
        }
    }

    /**
     * Reset to defaults. Intended for tests.
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$root = self::DEFAULT_ROOT;
        self::$commandPrefix = self::DEFAULT_COMMAND_PREFIX;
        self::$bakePrefix = self::DEFAULT_BAKE_PREFIX;
        self::$commandPrefixLocked = false;
        self::$bakePrefixLocked = false;
    }

    /**
     * Active Configure root.
     *
     * @return string
     */
    public static function root(): string
    {
        return self::$root;
    }

    /**
     * Active console command prefix.
     *
     * @return string
     */
    public static function commandPrefix(): string
    {
        return self::$commandPrefix;
    }

    /**
     * Active bake prefix.
     *
     * @return string
     */
    public static function bakePrefix(): string
    {
        return self::$bakePrefix;
    }

    /**
     * Config file name derived from the root (`Mcp` -> `mcp.php`).
     *
     * @return string
     */
    public static function fileName(): string
    {
        $snake = strtolower((string)preg_replace('/(?<!^)[A-Z]/', '_$0', self::$root));

        return $snake . '.php';
    }

    /**
     * Check a path under the active root.
     *
     * @param string $path Dot path without root, for example `Servers`
     * @return bool
     */
    public static function check(string $path = ''): bool
    {
        return Configure::check(self::key($path));
    }

    /**
     * Read a path under the active root.
     *
     * @param string $path Dot path without root, for example `Servers`
     * @param mixed $default Default value
     * @return mixed
     */
    public static function read(string $path, mixed $default = null): mixed
    {
        if ($path === '') {
            return Configure::read(self::$root, $default);
        }

        return Configure::read(self::key($path), $default);
    }

    /**
     * Write a path under the active root.
     *
     * @param string $path Dot path without root, for example `local`
     * @param mixed $value Value
     * @return void
     */
    public static function write(string $path, mixed $value): void
    {
        Configure::write(self::key($path), $value);
    }

    /**
     * Delete a path under the active root.
     *
     * @param string $path Dot path without root, for example `local`
     * @return void
     */
    public static function delete(string $path): void
    {
        Configure::delete(self::key($path));
    }

    /**
     * Full console command name (`start` -> `mcp start`).
     *
     * @param string $name Command name without prefix
     * @return string
     */
    public static function command(string $name): string
    {
        return self::$commandPrefix . ' ' . ltrim($name);
    }

    /**
     * Full bake command name (`tool` -> `bake mcp_tool`).
     *
     * @param string $name Bake subject without prefix, for example `tool`
     * @return string
     */
    public static function bake(string $name): string
    {
        return 'bake ' . self::$bakePrefix . '_' . ltrim($name, '_');
    }

    /**
     * Ensure configuration is loaded for the active root.
     *
     * Host file (`CONFIG . fileName()`) wins when present. Otherwise the
     * plugin default `config/mcp.php` (which declares the `Mcp` branch) is
     * copied under the active root. No-op when the root already exists.
     *
     * @param string $pluginConfigPath Plugin default config file path
     * @return void
     */
    public static function ensureLoaded(string $pluginConfigPath): void
    {
        if (Configure::check(self::$root)) {
            self::applyPrefixesFromConfig();

            return;
        }

        $hostFile = CONFIG . self::fileName();
        if (file_exists($hostFile)) {
            Configure::load(pathinfo(self::fileName(), PATHINFO_FILENAME), 'default');
            self::applyPrefixesFromConfig();

            return;
        }

        if (is_file($pluginConfigPath)) {
            /** @var mixed $data */
            $data = require $pluginConfigPath;
            if (is_array($data)) {
                if (array_key_exists(self::$root, $data)) {
                    Configure::write(self::$root, $data[self::$root]);
                } elseif (array_key_exists(self::DEFAULT_ROOT, $data)) {
                    Configure::write(self::$root, $data[self::DEFAULT_ROOT]);
                }
            }
        }

        self::applyPrefixesFromConfig();
    }

    /**
     * Apply `command_prefix` / `bake_prefix` from config when init options did not lock them.
     *
     * @return void
     */
    public static function applyPrefixesFromConfig(): void
    {
        if (!self::$commandPrefixLocked) {
            $prefix = self::read('command_prefix', self::read('commandPrefix'));
            if (is_string($prefix) && trim($prefix) !== '') {
                self::$commandPrefix = trim($prefix);
            }
        }

        if (!self::$bakePrefixLocked) {
            $prefix = self::read('bake_prefix', self::read('bakePrefix'));
            if (is_string($prefix) && trim($prefix) !== '') {
                self::$bakePrefix = trim($prefix);
            }
        }
    }

    /**
     * Full Configure key for a path under the active root.
     *
     * @param string $path Dot path without root
     * @return string
     */
    private static function key(string $path): string
    {
        if ($path === '') {
            return self::$root;
        }

        return self::$root . '.' . $path;
    }
}
