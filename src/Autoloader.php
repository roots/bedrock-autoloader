<?php

namespace Roots\Bedrock\Autoloader;

/**
 * Class Autoloader
 *
 * @author Roots
 *
 * @link https://roots.io/
 */
class Autoloader
{
    /** @var int Seconds a file must go unmodified before its size is remembered */
    private const SETTLE_SECONDS = 60;

    /** @var int Seconds a size another server remembered is kept after it was last remembered */
    private const RETAIN_SECONDS = 3600;

    /** @var int Seconds a plugin no server has reported is kept, so it isn't treated as new if it comes back */
    private const PLUGIN_RETAIN_SECONDS = 86_400;

    /** @var int Times a write is tried again when another server wrote the cache meanwhile */
    private const WRITE_ATTEMPTS = 3;

    /**
     * @var array Store Autoloader cache and site option
     *
     * The cache describes the files of every server sharing the database:
     *
     * - plugins: plugin data keyed by relative path
     * - count: number of plugin directories, read by earlier versions
     * - seen: when each plugin was last reported by a server that has it,
     *   keyed by relative path
     * - sizes: when each known size of each plugin file was remembered,
     *   keyed by relative path, then by size
     * - ignored: the same for files without a plugin header
     * - new: plugins waiting for their activation hooks, as relative paths
     *
     * On single site it's autoloaded, so reading it costs no query.
     */
    private $cache;

    /** @var array Autoloaded plugins */
    private $autoPlugins;

    /** @var array Autoloaded mu-plugins */
    private $muPlugins;

    /** @var array Plugin data of the plugins this server has, keyed by relative path */
    private $localPlugins = [];

    /** @var array<string, array|null> Stats of this server's candidate files, see fileStat() */
    private $stats = [];

    /** @var array Plugins selected for loading after discovery and filtering */
    private $selectedPluginEntryPoints;

    /** @var array Plugins confirmed as included at file scope */
    private $loadedPluginEntryPoints;

    /** @var bool Whether boot() has already run */
    private $booted = false;

    public function __construct(
        private string $muPluginDir,
    ) {}

    /**
     * Discover, filter, and return absolute paths to plugin entrypoints.
     *
     * Returns the same list on subsequent calls.
     *
     * @return array<string> Absolute paths for inclusion at file scope
     */
    public function boot(): array
    {
        if (! $this->booted) {
            $this->booted = true;

            if (is_admin()) {
                add_filter('show_advanced_plugins', [$this, 'showInAdmin'], 0, 2);
            }

            $this->loadPlugins();
        }

        return array_map(fn ($plugin) => $this->muPluginDir . '/' . $plugin, $this->selectedPluginEntryPoints ?? []);
    }

    /**
     * Run some checks then autoload our plugins.
     */
    private function loadPlugins()
    {
        // Plugins may rely on functions from this file (e.g. is_plugin_active())
        // being available on the front end, which has always been the case
        // because discovery used to run on every request. Keep loading it.
        require_once ABSPATH . 'wp-admin/includes/plugin.php';

        $this->cache = $this->normalize(
            is_multisite() ? get_site_option('bedrock_autoloader') : get_option('bedrock_autoloader'),
        );
        $this->scan();

        $filtered = apply_filters(
            'bedrock_autoloader_load_plugins',
            array_keys($this->localPlugins),
            $this->localPlugins,
        );
        // Every entry left compares equal to a plugin path, so it can be cast to that string.
        $this->selectedPluginEntryPoints = array_map(
            strval(...),
            array_values(array_intersect((array) $filtered, array_keys($this->localPlugins))),
        );
    }

    /**
     * Mark plugins as loaded after file-scope includes and register activation hooks.
     *
     * Must be called by the bootstrap file after including the plugins returned
     * by boot(). This ensures activation hooks only fire for plugins whose
     * files were actually included. Idempotent.
     */
    public function markLoaded(): void
    {
        if (isset($this->loadedPluginEntryPoints)) {
            return;
        }

        $this->loadedPluginEntryPoints = $this->selectedPluginEntryPoints ?? [];

        add_action('init', [$this, 'pluginHooks'], 0);
    }

    /**
     * Filter show_advanced_plugins to display the autoloaded plugins.
     *
     * Reads every candidate file's header again, so the list is current.
     *
     * @param  $show  bool Whether to show the advanced plugins for the specified plugin type.
     * @param  $type  string The plugin type, i.e., `mustuse` or `dropins`
     * @return bool We return `false` to prevent WordPress from overriding our work
     *              {@internal We add the plugin details ourselves, so we return false to disable the filter.}
     */
    public function showInAdmin($show, $type)
    {
        $screen = get_current_screen();
        $current = is_multisite() ? 'plugins-network' : 'plugins';

        // The list table can be built where there's no current screen.
        if ($screen?->base !== $current || $type !== 'mustuse' || ! current_user_can('activate_plugins')) {
            return $show;
        }

        $this->localPlugins = [];
        $this->read(array_keys($this->stats));
        $this->muPlugins = get_mu_plugins();

        $this->autoPlugins = array_map(function ($auto_plugin) {
            $auto_plugin['Name'] .= ' *';

            return $auto_plugin;
        }, $this->localPlugins);

        $GLOBALS['plugins']['mustuse'] = array_unique(array_merge($this->autoPlugins, $this->muPlugins), SORT_REGULAR);

        return false;
    }

    /**
     * Find the plugins this server has.
     *
     * A file is trusted to be a plugin, or not, while its size is one
     * remembered for it as such; any other file has its header read. So
     * nothing is read while nothing changes, and a header added or removed
     * is noticed unless the file keeps the same size (the plugins screen
     * reads every header again). Plugins only other servers have (e.g.
     * during a rolling deploy that adds or removes one) are skipped, not
     * dropped, so servers holding different files don't rewrite the cache.
     */
    private function scan()
    {
        $candidates = $this->findCandidates();
        $this->stats = array_combine($candidates, array_map($this->fileStat(...), $candidates));

        $unknown = [];

        foreach ($this->stats as $file => $stat) {
            if (isset($this->cache['plugins'][$file]) && $this->isKnownSize('sizes', $file, $stat)) {
                $this->localPlugins[$file] = $this->cache['plugins'][$file];
                continue;
            }

            if (! $this->isKnownSize('ignored', $file, $stat)) {
                $unknown[] = $file;
            }
        }

        $this->read($unknown);
    }

    /**
     * Read the headers of the given files, then record what this server has,
     * if there's anything new to record or its plugins are due to be reported.
     *
     * @param  array<string>  $files  Relative paths of candidate files
     */
    private function read(array $files)
    {
        $plugins = $files === [] ? [] : $this->discoverPlugins($files);
        $sizes = $this->settledSizes($files);

        $this->localPlugins = array_merge($this->localPlugins, $plugins);
        ksort($this->localPlugins);

        $stale = time() - intdiv(self::PLUGIN_RETAIN_SECONDS, 2);
        $unreported = array_filter(
            array_keys($this->localPlugins),
            fn ($file) => (int) ($this->cache['seen'][$file] ?? 0) <= $stale,
        );

        // A plugin new to the cache has not been reported either, and a cache
        // from an earlier version has no pending activations yet
        if ($sizes === [] && $unreported === [] && $this->cache['new'] !== null) {
            return;
        }

        $this->save(array_intersect_key($sizes, $plugins), array_diff_key($sizes, $plugins));
    }

    /**
     * Discover autoloadable plugins in the mu-plugins directory.
     *
     * Reads the header of each candidate file and keeps the ones with a
     * valid plugin header.
     *
     * @param  array<string>  $candidates  Relative candidate paths from findCandidates()
     * @return array Plugin data keyed by relative path (e.g. 'plugin-dir/plugin-file.php')
     */
    private function discoverPlugins(array $candidates)
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';

        // After a deploy that swaps a symlink, PHP may still resolve paths to the
        // previous release when opening files, while glob() already lists the new
        // one. Clear its path caches so headers are read from the files listed.
        clearstatcache(true);

        $plugins = [];

        foreach ($candidates as $relativePath) {
            $data = get_plugin_data($this->muPluginDir . '/' . $relativePath, false, false);

            // Same check as WordPress's get_plugins()
            // @mago-expect lint:no-empty
            if (empty($data['Name'])) {
                continue;
            }

            $plugins[$relativePath] = $data;
        }

        return $plugins;
    }

    /**
     * List the files that could be autoloaded plugins: PHP files one level
     * below the mu-plugins directory. Only reads directory entries.
     *
     * @return array<string> Relative paths (e.g. 'plugin-dir/plugin-file.php')
     */
    private function findCandidates(): array
    {
        // Match characters glob() treats as special in the directory itself
        // literally. Windows ignores backslash escapes, so there each wildcard
        // goes in a class of its own instead (e.g. "[[]").
        $dir = DIRECTORY_SEPARATOR === '\\'
            ? preg_replace('/[*?[]/', '[$0]', $this->muPluginDir)
            : addcslashes($this->muPluginDir, '\\*?[');

        return array_map(
            fn ($file) => basename(dirname($file)) . '/' . basename($file),
            glob($dir . '/*/*.php', GLOB_NOSORT) ?: [],
        );
    }

    /**
     * Pick the files whose current size can be remembered.
     *
     * Servers running different versions of a file (e.g. old and new pods
     * during a rolling deploy) each add their own size, so none of them keeps
     * rewriting the cache.
     *
     * A file is left out, and read again on a later request, if it changed
     * while its header was being read, can't be read, or was modified in the
     * last minute and so may still be being written (e.g. by an in-place deploy).
     *
     * @param  array<string>  $files  Relative paths of files whose header was read
     * @return array<string, int> Sizes to remember, keyed by relative path
     */
    private function settledSizes(array $files): array
    {
        $now = time();
        $sizes = [];

        foreach ($files as $file) {
            $stat = $this->stats[$file] ?? null;

            if (
                $stat === null
                || $stat !== $this->fileStat($file)
                || ! is_readable($this->muPluginDir . '/' . $file)
                || abs($now - $stat['mtime']) < self::SETTLE_SECONDS
            ) {
                continue;
            }

            $sizes[$file] = $stat['size'];
        }

        return $sizes;
    }

    /**
     * Add sizes to the remembered ones and drop the ones just found to be
     * wrong, then forget sizes that no server has remembered within the last
     * hour, other than the current size of this server's files, so files that
     * are gone or changed long ago don't build up.
     *
     * @param  array  $remembered  Remembered sizes, see $cache
     * @param  array<string, int>  $sizes  Sizes to remember, keyed by relative path
     * @param  array<string, int>  $wrong  Sizes to drop, keyed by relative path
     * @return array Remembered sizes, see $cache
     */
    private function rememberSizes(array $remembered, array $sizes, array $wrong): array
    {
        $now = time();
        $remembered = array_map(static fn ($times) => is_array($times) ? $times : [], $remembered);

        foreach ($wrong as $file => $size) {
            unset($remembered[$file][$size]);
        }

        foreach ($sizes as $file => $size) {
            $remembered[$file][$size] ??= $now;
        }

        foreach ($remembered as $file => $times) {
            $remembered[$file] = $this->forgetOldSizes($file, $times);
        }

        return array_filter($remembered);
    }

    /**
     * @param  array<int, int>  $times  When each size of a file was remembered, keyed by size
     * @return array<int, int>
     */
    private function forgetOldSizes(string $file, array $times): array
    {
        $threshold = time() - self::RETAIN_SECONDS;

        return array_filter(
            $times,
            fn ($time, $size) => $size === ($this->stats[$file]['size'] ?? null) || (int) $time > $threshold,
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * Write the cache: what's stored now, merged with what this server has.
     *
     * The stored cache is read again first, since another server may have
     * changed it during this request, so nothing it added is lost; if
     * another server writes it before this one does, it's read and merged
     * again. Plugins
     * this server has are added and reported about twice a day; plugins no
     * server has reported for a day are dropped. Plugins new to every server
     * wait for their activation hooks.
     *
     * @param  array<string, int>  $pluginSizes  Sizes of plugin files to remember
     * @param  array<string, int>  $ignoredSizes  Sizes of files without a plugin header to remember
     */
    private function save(array $pluginSizes, array $ignoredSizes)
    {
        $attempts = 0;
        $known = $this->cache['plugins'];

        do {
            $stored = $this->freshCache();

            // New to every server: neither stored now nor when this request started,
            // so a plugin another server's write dropped meanwhile isn't new again
            $new = array_diff_key($this->localPlugins, $stored['plugins'], $known);

            [$plugins, $seen] = $this->report(array_merge($stored['plugins'], $this->localPlugins), $stored['seen']);

            ksort($plugins);
            ksort($seen);

            $pending = array_intersect(array_unique([...$stored['new'], ...array_keys($new)]), array_keys($plugins));
            sort($pending);

            $this->cache = [
                'plugins' => $plugins,
                'seen' => $seen,
                'sizes' => $this->rememberSizes($stored['sizes'], $pluginSizes, $ignoredSizes),
                'ignored' => $this->rememberSizes($stored['ignored'], $ignoredSizes, $pluginSizes),
                'new' => $pending,
            ];
        } while ($this->store($this->cache, $stored['raw']) === false && ++$attempts < self::WRITE_ATTEMPTS);
    }

    /**
     * Report the plugins this server has, if not reported in the last 12
     * hours, and drop plugins no server has reported for a day.
     *
     * @param  array  $plugins  Plugin data keyed by relative path
     * @param  array  $seen  When each plugin was last reported, see $cache
     * @return array{0: array, 1: array} The plugins and when each was last reported
     */
    private function report(array $plugins, array $seen): array
    {
        $now = time();
        $seen = array_intersect_key($seen, $plugins) + array_fill_keys(array_keys($plugins), $now);

        foreach ($seen as $file => $time) {
            $local = isset($this->localPlugins[$file]);

            if ($local && (int) $time <= ($now - intdiv(self::PLUGIN_RETAIN_SECONDS, 2))) {
                $seen[$file] = $now;
            }

            if (! $local && (int) $time <= ($now - self::PLUGIN_RETAIN_SECONDS)) {
                unset($plugins[$file], $seen[$file]);
            }
        }

        return [$plugins, $seen];
    }

    /**
     * Fill in what's missing or malformed in a stored cache.
     *
     * @return array{plugins: array, seen: array, sizes: array, ignored: array, new: array<string>|null}
     *               new is null in a cache from an earlier version
     */
    private function normalize(mixed $cache): array
    {
        $cache = is_array($cache) ? $cache : [];
        $normalized = [];

        foreach (['plugins', 'seen', 'sizes', 'ignored'] as $key) {
            $normalized[$key] = is_array($cache[$key] ?? null) ? $cache[$key] : [];
        }

        // Times are written as integers; anything else is treated as missing.
        $normalized['seen'] = array_filter($normalized['seen'], is_int(...));

        foreach (['sizes', 'ignored'] as $key) {
            $normalized[$key] = array_map(static fn ($times) => (
                is_array($times) ? array_filter($times, is_int(...)) : []
            ), $normalized[$key]);
        }

        $normalized['new'] = is_array($cache['new'] ?? null)
            ? array_values(array_unique(array_filter($cache['new'], is_string(...))))
            : null;

        return $normalized;
    }

    /**
     * Read the cache as stored in the database now, rather than as cached
     * earlier in this request, along with its stored form (raw: null if
     * there's none) to write it back against, see store().
     *
     * Earlier versions keep pending activations in an option of their own,
     * which is kept in step with the cache so servers running them during a
     * rolling deploy or after a rollback don't lose them. A cache they wrote
     * has none of its own, so they're read from their option instead. It's
     * written after the cache, not along with it, so it isn't read otherwise:
     * it may not have caught up with another server's write yet.
     *
     * @return array{plugins: array, seen: array, sizes: array, ignored: array, new: array<string>, raw: string|null}
     */
    private function freshCache(): array
    {
        global $wpdb;

        $raw = is_multisite()
            ? $wpdb->get_var($wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d LIMIT 1",
                'bedrock_autoloader',
                get_current_network_id(),
            ))
            : $wpdb->get_var($wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
                'bedrock_autoloader',
            ));
        $raw = is_string($raw) ? $raw : null;

        $cache = $this->normalize($raw === null ? null : maybe_unserialize($raw));
        $cache['raw'] = $raw;

        if ($cache['new'] !== null) {
            return $cache;
        }

        $network = get_current_network_id();
        wp_cache_delete("{$network}:bedrock_autoloader_new_plugins", 'site-options');
        wp_cache_delete('bedrock_autoloader_new_plugins', 'options');
        $legacy = get_site_option('bedrock_autoloader_new_plugins');
        $cache['new'] = is_array($legacy) ? array_map(strval(...), array_keys($legacy)) : [];

        return $cache;
    }

    /**
     * Write the cache, unless another server has written it since it was
     * read, along with what earlier versions read: the number of plugin
     * directories, and pending activations in their own option.
     *
     * The database row is only updated if it still holds what was read, so
     * of two servers writing at once, one fails and reads it again.
     *
     * @param  array{plugins: array, seen: array, sizes: array, ignored: array, new: array<string>}  $cache
     * @param  string|null  $raw  The stored form it was read from, see freshCache()
     * @return bool|null Whether it was written or already stored, or null if the database refused it
     */
    private function store(array $cache, ?string $raw): ?bool
    {
        global $wpdb;

        $cache = [
            'plugins' => $cache['plugins'],
            'count' => count(array_unique(array_map(dirname(...), array_keys($cache['plugins'])))),
            'seen' => $cache['seen'],
            'sizes' => $cache['sizes'],
            'ignored' => $cache['ignored'],
            'new' => $cache['new'],
        ];
        $serialized = maybe_serialize($cache);
        $network = get_current_network_id();

        // Nothing stored yet, so nothing another server wrote can be lost
        if ($raw === null) {
            is_multisite()
                ? update_site_option('bedrock_autoloader', $cache)
                : update_option('bedrock_autoloader', $cache, true);
        }

        if ($raw !== null && $raw !== $serialized) {
            $updated = is_multisite()
                ? $wpdb->query($wpdb->prepare(
                    "UPDATE {$wpdb->sitemeta} SET meta_value = %s WHERE meta_key = %s AND site_id = %d AND meta_value = %s",
                    $serialized,
                    'bedrock_autoloader',
                    $network,
                    $raw,
                ))
                : $wpdb->query($wpdb->prepare(
                    "UPDATE {$wpdb->options} SET option_value = %s, autoload = %s WHERE option_name = %s AND option_value = %s",
                    $serialized,
                    function_exists('wp_autoload_values_to_autoload') ? 'on' : 'yes',
                    'bedrock_autoloader',
                    $raw,
                ));

            // Another server wrote the cache since it was read, or the database refused it.
            // More than one row is fine: sitemeta has no unique key, so it can hold duplicates.
            if (! $updated) {
                return $updated === 0 ? false : null;
            }
        }

        // Also when it was already stored, since this request may have started from a stale copy.
        // Autoloaded on single site, so it's cached with the other autoloaded options.
        if ($raw !== null) {
            wp_cache_delete("{$network}:bedrock_autoloader", 'site-options');
            wp_cache_delete('alloptions', 'options');
        }

        // Core leaves its cached copy alone if the database already has this value,
        // so a stale one could keep it from writing at all
        wp_cache_delete("{$network}:bedrock_autoloader_new_plugins", 'site-options');
        wp_cache_delete('bedrock_autoloader_new_plugins', 'options');
        update_site_option('bedrock_autoloader_new_plugins', array_intersect_key(
            $cache['plugins'],
            array_flip($cache['new']),
        ));

        return true;
    }

    /**
     * This accounts for the plugin hooks that would run if the plugins were
     * loaded as usual. Plugins are removed by deletion, so there's no way
     * to deactivate or uninstall.
     *
     * A pending activation is written off the list before its hook runs, and
     * only runs if that write wasn't beaten by another server's, so a hook
     * runs once even if several servers load the plugin at the same time.
     */
    public function pluginHooks()
    {
        if (! isset($this->loadedPluginEntryPoints)) {
            return;
        }

        if (array_intersect($this->cache['new'] ?? [], $this->loadedPluginEntryPoints) === []) {
            return;
        }

        for ($attempt = 0; $attempt < self::WRITE_ATTEMPTS; $attempt++) {
            $stored = $this->freshCache();
            $activate = array_values(array_intersect($stored['new'], $this->loadedPluginEntryPoints));

            if ($activate === []) {
                return;
            }

            $stored['new'] = array_values(array_diff($stored['new'], $activate));

            $claimed = $this->store($stored, $stored['raw']);

            // Fired only if this server's write claimed them, and not retried if the database refused it
            foreach ($claimed ? $activate : [] as $plugin_file) {
                do_action('activate_' . $plugin_file);
            }

            if ($claimed !== false) {
                return;
            }
        }
    }

    /**
     * Whether a file's current size is remembered in the given part of the cache.
     *
     * @param  'sizes'|'ignored'  $key
     * @param  array|null  $stat  The file's current stat, see fileStat()
     */
    private function isKnownSize(string $key, string $file, ?array $stat): bool
    {
        $sizes = $this->cache[$key][$file] ?? null;

        return $stat !== null && is_array($sizes) && isset($sizes[$stat['size']]);
    }

    /**
     * Get what's needed to tell whether a candidate file has changed.
     *
     * @return array{size: int, mtime: int, ctime: int, ino: int}|null Null if the file is gone
     */
    private function fileStat(string $candidate): ?array
    {
        // A file listed a moment ago may have been removed since, e.g. by a deploy.
        // @mago-expect lint:no-error-control-operator
        $stat = @stat($this->muPluginDir . '/' . $candidate);

        return (
            $stat === false
                ? null
                : ['size' => $stat['size'], 'mtime' => $stat['mtime'], 'ctime' => $stat['ctime'], 'ino' => $stat['ino']]
        );
    }
}
