<?php

declare(strict_types=1);

/**
 * A minimal stand-in for the parts of WordPress the autoloader uses: site
 * options, hooks, and the admin screen. Options persist across simulated
 * requests, like the database; everything else is reset per request.
 *
 * get_plugin_data() and get_mu_plugins() live in
 * tests/fixtures/wp/wp-admin/includes/plugin.php, as they do in WordPress.
 */
// One static property per piece of WordPress state the tests control or inspect.
// @mago-expect lint:too-many-properties
final class WordPress
{
    /** @var array<string, mixed> */
    public static array $options = [];

    /** @var array<string, array<int, array<string, array{0: callable, 1: int}>>> */
    public static array $hooks = [];

    /** @var array<int, string> Actions fired during the current request, in order */
    public static array $actions = [];

    /** @var array<int, string> Options written during the current request, in order */
    public static array $writes = [];

    /** @var int Plugin headers read during the current request */
    public static int $headerReads = 0;

    /** @var (callable(string): void)|null Called with the path of each file after its plugin header is read */
    public static $onHeaderRead = null;

    public static bool $admin = false;

    public static bool $multisite = false;

    public static string $screen = 'plugins';

    public static bool $canActivatePlugins = true;

    /** The directory get_mu_plugins() reads, like WPMU_PLUGIN_DIR */
    public static string $muPluginDir = '';

    /**
     * Forget everything, including options: a fresh install.
     */
    public static function reset(): void
    {
        self::$options = [];
        self::$admin = false;
        self::$multisite = false;
        self::$screen = 'plugins';
        self::$canActivatePlugins = true;
        self::$muPluginDir = '';
        self::$onHeaderRead = null;
        self::newRequest();
        unset($GLOBALS['plugins']);
    }

    /**
     * Start a new request: hooks and counters reset, options persist.
     */
    public static function newRequest(): void
    {
        self::$hooks = [];
        self::$actions = [];
        self::$writes = [];
        self::$headerReads = 0;
    }

    /**
     * Like WordPress, adding the same callback at the same priority again does nothing.
     */
    public static function addHook(string $hook, callable $callback, int $priority, int $acceptedArgs): void
    {
        $id = match (true) {
            is_string($callback) => $callback,
            is_object($callback) => 'object:' . spl_object_id($callback),
            is_object($callback[0]) => spl_object_id($callback[0]) . $callback[1],
            default => $callback[0] . '::' . $callback[1],
        };

        self::$hooks[$hook][$priority][$id] = [$callback, $acceptedArgs];
    }

    /**
     * Run the callbacks for a hook, passing the filtered value along.
     *
     * @param array<int, mixed> $args
     */
    public static function runHook(string $hook, mixed $value, array $args): mixed
    {
        $callbacks = self::$hooks[$hook] ?? [];
        ksort($callbacks);

        foreach ($callbacks as $priority) {
            foreach ($priority as [$callback, $acceptedArgs]) {
                $value = $callback(...array_slice([$value, ...$args], 0, $acceptedArgs));
            }
        }

        return $value;
    }
}

function get_site_option(string $option, mixed $default = false): mixed
{
    return WordPress::$options[$option] ?? $default;
}

function update_site_option(string $option, mixed $value): bool
{
    // Like WordPress, an unchanged value isn't written.
    if (array_key_exists($option, WordPress::$options) && WordPress::$options[$option] === $value) {
        return false;
    }

    WordPress::$options[$option] = $value;
    WordPress::$writes[] = $option;

    return true;
}

function add_filter(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
{
    WordPress::addHook($hook, $callback, $priority, $acceptedArgs);

    return true;
}

function add_action(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
{
    WordPress::addHook($hook, $callback, $priority, $acceptedArgs);

    return true;
}

function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
{
    return WordPress::runHook($hook, $value, $args);
}

function do_action(string $hook, mixed ...$args): void
{
    WordPress::$actions[] = $hook;
    WordPress::runHook($hook, $args[0] ?? '', array_slice($args, 1));
}

function is_admin(): bool
{
    return WordPress::$admin;
}

function is_multisite(): bool
{
    return WordPress::$multisite;
}

function get_current_screen(): object
{
    return (object) ['base' => WordPress::$screen];
}

function current_user_can(string $capability): bool
{
    return $capability === 'activate_plugins' && WordPress::$canActivatePlugins;
}
