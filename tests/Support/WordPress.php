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
    /** @var array<string, mixed> Options as stored in the database */
    public static array $options = [];

    /** @var array<string, bool> Whether each single site option is autoloaded, as stored in the database */
    public static array $autoload = [];

    /** @var array<string, mixed> The object cache for the current request, keyed by "group|key" */
    public static array $objectCache = [];

    /** @var array<string, array<int, array<string, array{0: callable, 1: int}>>> */
    public static array $hooks = [];

    /** @var array<int, string> Actions fired during the current request, in order */
    public static array $actions = [];

    /** @var array<int, string> Options written during the current request, in order */
    public static array $writes = [];

    /** @var int Plugin headers read during the current request */
    public static int $headerReads = 0;

    /** @var array<int, string> Options read from the database during the current request, in order */
    public static array $optionReads = [];

    /** @var (callable(string): void)|null Called with the path of each file after its plugin header is read */
    public static $onHeaderRead = null;

    /** @var (callable(string): void)|null Called with the option's name after it's read straight from the database */
    public static $onDatabaseRead = null;

    /** @var (callable(string): void)|null Called with the option's name before it's updated straight in the database */
    public static $beforeDatabaseWrite = null;

    public static bool $admin = false;

    public static bool $multisite = false;

    /** Whether the object cache persists across requests and servers, like Redis */
    public static bool $persistentObjectCache = false;

    /** The current admin screen's base, or null where there's no current screen */
    public static ?string $screen = 'plugins';

    public static bool $canActivatePlugins = true;

    /** The directory get_mu_plugins() reads, like WPMU_PLUGIN_DIR */
    public static string $muPluginDir = '';

    /**
     * Forget everything, including options: a fresh install.
     */
    public static function reset(): void
    {
        self::$options = [];
        self::$autoload = [];
        $GLOBALS['wpdb'] = new FakeWpdb();
        self::$admin = false;
        self::$multisite = false;
        self::$persistentObjectCache = false;
        self::$screen = 'plugins';
        self::$canActivatePlugins = true;
        self::$muPluginDir = '';
        self::$onHeaderRead = null;
        self::$onDatabaseRead = null;
        self::$beforeDatabaseWrite = null;
        self::newRequest();
        unset($GLOBALS['plugins']);
    }

    /**
     * Start a new request: hooks and counters reset, options persist.
     */
    /**
     * Like the database update in update_option(): no rows change when the
     * stored value is already the same, and then core leaves its cached copy alone.
     */
    public static function changeStored(string $option, mixed $value): bool
    {
        if (self::$beforeDatabaseWrite !== null) {
            (self::$beforeDatabaseWrite)($option);
        }

        if (
            array_key_exists($option, self::$options)
            && maybe_serialize(self::$options[$option]) === maybe_serialize($value)
        ) {
            return false;
        }

        self::$options[$option] = $value;

        return true;
    }

    public static function newRequest(): void
    {
        self::$hooks = [];
        self::$objectCache = self::$persistentObjectCache ? self::$objectCache : [];
        self::$actions = [];
        self::$writes = [];
        self::$headerReads = 0;
        self::$optionReads = [];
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

/**
 * Like WordPress, autoloaded options are read from the database together, as
 * "alloptions", the first time any option is needed in a request. Any other
 * option is read on its own once per request. Both are then served from the
 * object cache until wp_cache_delete() drops them. Missing options are cached
 * as "notoptions".
 */
function wp_load_alloptions(): array
{
    if (! array_key_exists('options|alloptions', WordPress::$objectCache)) {
        WordPress::$optionReads[] = 'alloptions';
        WordPress::$objectCache['options|alloptions'] = array_intersect_key(
            WordPress::$options,
            array_filter(WordPress::$autoload),
        );
    }

    return WordPress::$objectCache['options|alloptions'];
}

function get_option(string $option, mixed $default = false): mixed
{
    $cache = &WordPress::$objectCache;
    $alloptions = wp_load_alloptions();

    if (isset($cache['options|notoptions'][$option])) {
        return $default;
    }

    if (array_key_exists($option, $alloptions)) {
        return $alloptions[$option];
    }

    if (array_key_exists("options|{$option}", $cache)) {
        return $cache["options|{$option}"];
    }

    WordPress::$optionReads[] = $option;

    if (! array_key_exists($option, WordPress::$options)) {
        $cache['options|notoptions'][$option] = true;

        return $default;
    }

    return $cache["options|{$option}"] = WordPress::$options[$option];
}

/**
 * Like WordPress, a value equal to the cached one isn't written, so neither
 * is a change of autoload alone.
 */
function update_option(string $option, mixed $value, ?bool $autoload = null): bool
{
    if (get_option($option, null) === $value || ! WordPress::changeStored($option, $value)) {
        return false;
    }

    WordPress::$autoload[$option] = $autoload ?? WordPress::$autoload[$option] ?? true;
    WordPress::$writes[] = $option;

    $cache = &WordPress::$objectCache;
    unset($cache['options|notoptions'][$option], $cache["options|{$option}"], $cache['options|alloptions'][$option]);

    if (WordPress::$autoload[$option]) {
        wp_load_alloptions();
        $cache['options|alloptions'][$option] = $value;
    }

    if (! WordPress::$autoload[$option]) {
        $cache["options|{$option}"] = $value;
    }

    return true;
}

function delete_option(string $option): bool
{
    if (! array_key_exists($option, WordPress::$options)) {
        return false;
    }

    unset(
        WordPress::$options[$option],
        WordPress::$autoload[$option],
        WordPress::$objectCache["options|{$option}"],
        WordPress::$objectCache['options|alloptions'][$option],
    );
    WordPress::$writes[] = "delete:{$option}";

    return true;
}

/**
 * Like WordPress, network options are site options on single site, stored
 * with autoload off. On multisite they're read once per request and then
 * served from the object cache.
 */
function get_site_option(string $option, mixed $default = false): mixed
{
    if (! WordPress::$multisite) {
        return get_option($option, $default);
    }

    $cache = &WordPress::$objectCache;

    if (isset($cache['site-options|1:notoptions'][$option])) {
        return $default;
    }

    if (array_key_exists("site-options|1:{$option}", $cache)) {
        return $cache["site-options|1:{$option}"];
    }

    WordPress::$optionReads[] = $option;

    if (! array_key_exists($option, WordPress::$options)) {
        $cache['site-options|1:notoptions'][$option] = true;

        return $default;
    }

    return $cache["site-options|1:{$option}"] = WordPress::$options[$option];
}

function update_site_option(string $option, mixed $value): bool
{
    if (! WordPress::$multisite) {
        return update_option($option, $value, false);
    }

    if (get_site_option($option, null) === $value || ! WordPress::changeStored($option, $value)) {
        return false;
    }

    WordPress::$writes[] = $option;
    WordPress::$objectCache["site-options|1:{$option}"] = $value;
    unset(WordPress::$objectCache['site-options|1:notoptions'][$option]);

    return true;
}

function delete_site_option(string $option): bool
{
    if (! WordPress::$multisite) {
        return delete_option($option);
    }

    if (! array_key_exists($option, WordPress::$options)) {
        return false;
    }

    unset(WordPress::$options[$option], WordPress::$objectCache["site-options|1:{$option}"]);
    WordPress::$writes[] = "delete:{$option}";

    return true;
}

function wp_cache_delete(string $key, string $group = ''): bool
{
    unset(WordPress::$objectCache["{$group}|{$key}"]);

    return true;
}

function get_current_network_id(): int
{
    return 1;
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

function get_current_screen(): ?object
{
    return WordPress::$screen === null ? null : (object) ['base' => WordPress::$screen];
}

function current_user_can(string $capability): bool
{
    return $capability === 'activate_plugins' && WordPress::$canActivatePlugins;
}

function maybe_serialize(mixed $data): mixed
{
    return is_array($data) || is_object($data) ? serialize($data) : $data;
}

function maybe_unserialize(mixed $data): mixed
{
    if (! is_string($data) || ! preg_match('/^(a|O|s|i|d|b|N):/', $data)) {
        return $data;
    }

    // Like WordPress, a value that doesn't unserialize comes back as false, quietly.
    set_error_handler(static fn (): bool => true);

    try {
        return unserialize($data);
    } finally {
        restore_error_handler();
    }
}

function wp_autoload_values_to_autoload(): array
{
    return ['yes', 'on', 'auto-on', 'auto'];
}
