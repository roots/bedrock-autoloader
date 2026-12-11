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
    /** @var int Seconds a file must go unmodified before it can be remembered as not a plugin */
    private const SETTLE_SECONDS = 60;

    /** @var int Seconds a size another server remembered is kept after it was last remembered */
    private const RETAIN_SECONDS = 3600;

    /**
     * @var array Store Autoloader cache and site option
     *
     * plugins: plugin data keyed by relative path; count: number of plugin
     * directories; ignored: for files known to have no plugin header, keyed by
     * relative path, the time each of their known sizes was remembered, keyed
     * by size.
     */
    private $cache;

    /** @var array Autoloaded plugins */
    private $autoPlugins;

    /** @var array Autoloaded mu-plugins */
    private $muPlugins;

    /** @var int Number of plugins */
    private $count;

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

        $this->checkCache();
        $this->validatePlugins();
        $this->checkCandidates();

        $filtered = apply_filters(
            'bedrock_autoloader_load_plugins',
            array_keys($this->cache['plugins']),
            $this->cache['plugins'],
        );
        // Every entry left compares equal to a plugin path, so it can be cast to that string.
        $this->selectedPluginEntryPoints = array_map(
            strval(...),
            array_values(array_intersect((array) $filtered, array_keys($this->cache['plugins']))),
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
     * @param  $show  bool Whether to show the advanced plugins for the specified plugin type.
     * @param  $type  string The plugin type, i.e., `mustuse` or `dropins`
     * @return bool We return `false` to prevent WordPress from overriding our work
     *              {@internal We add the plugin details ourselves, so we return false to disable the filter.}
     */
    public function showInAdmin($show, $type)
    {
        $screen = get_current_screen();
        $current = is_multisite() ? 'plugins-network' : 'plugins';

        if ($screen->base !== $current || $type !== 'mustuse' || ! current_user_can('activate_plugins')) {
            return $show;
        }

        $this->updateCache();

        $this->autoPlugins = array_map(function ($auto_plugin) {
            $auto_plugin['Name'] .= ' *';

            return $auto_plugin;
        }, $this->autoPlugins);

        $GLOBALS['plugins']['mustuse'] = array_unique(array_merge($this->autoPlugins, $this->muPlugins), SORT_REGULAR);

        return false;
    }

    /**
     * This sets the cache or calls for an update
     */
    private function checkCache()
    {
        $cache = get_site_option('bedrock_autoloader');

        if (
            $cache === false
            || isset($cache['plugins'], $cache['count'])
            && $this->countPluginDirs($cache['plugins']) !== $cache['count']
        ) {
            $this->updateCache();

            return;
        }

        $this->cache = $cache;
    }

    /**
     * Discover autoloadable plugins in the mu-plugins directory.
     *
     * Reads the header of every candidate file in the mu-plugin subdirectories
     * and keeps the ones with a valid plugin header.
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

        ksort($plugins);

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
        return array_map(
            fn ($file) => basename(dirname($file)) . '/' . basename($file),
            glob($this->muPluginDir . '/*/*.php', GLOB_NOSORT) ?: [],
        );
    }

    /**
     * Remember the current size of files that have no plugin header.
     *
     * A file is read again whenever its size isn't one remembered for it, so a
     * plugin header added to it later is noticed. Servers running different
     * versions of a file (e.g. old and new pods during a rolling deploy) each
     * add their own size, so none of them keeps rewriting the cache.
     *
     * A file is left out, and read again on a later request, if it changed
     * while its header was being read, can't be read, or was modified in the
     * last minute and so may still be being written (e.g. by an in-place deploy).
     *
     * @param  array  $ignored  Remembered sizes, see $cache
     * @param  array<string, array|null>  $before  File stats taken before the headers were read
     * @param  array<string>  $files  Relative paths of files found to have no plugin header
     * @return array Remembered sizes, see $cache
     */
    private function rememberIgnored(array $ignored, array $before, array $files): array
    {
        $now = time();

        foreach ($files as $file) {
            $stat = $before[$file] ?? null;

            if (
                $stat === null
                || $stat !== $this->fileStat($file)
                || ! is_readable($this->muPluginDir . '/' . $file)
                || abs($now - $stat['mtime']) < self::SETTLE_SECONDS
            ) {
                continue;
            }

            $sizes = is_array($ignored[$file] ?? null) ? $ignored[$file] : [];

            if (! isset($sizes[$stat['size']])) {
                $sizes[$stat['size']] = $now;
                $ignored[$file] = $sizes;
            }
        }

        return $ignored;
    }

    /**
     * Forget sizes that no server has remembered within the last hour, other
     * than the current size of this server's files, so files that are gone or
     * changed long ago don't build up between rebuilds.
     *
     * @param  array  $ignored  Remembered sizes, see $cache
     * @param  array<string, array|null>  $stats  Current stats of this server's files
     * @return array Remembered sizes, see $cache
     */
    private function forgetOld(array $ignored, array $stats): array
    {
        $threshold = time() - self::RETAIN_SECONDS;

        foreach ($ignored as $file => $sizes) {
            if (! is_array($sizes)) {
                unset($ignored[$file]);
                continue;
            }

            foreach ($sizes as $size => $remembered) {
                if ($size === ($stats[$file]['size'] ?? null) || (int) $remembered > $threshold) {
                    continue;
                }

                unset($ignored[$file][$size]);
            }

            if ($ignored[$file] === []) {
                unset($ignored[$file]);
            }
        }

        return $ignored;
    }

    /**
     * Get the plugins and mu-plugins from the mu-plugin path and remove duplicates.
     * Check cache against current plugins for newly activated plugins.
     * After that, we can update the cache.
     */
    private function updateCache()
    {
        // List and stat files before reading headers, so a file that appears or
        // changes in between is read again on the next request.
        $candidates = $this->findCandidates();
        $stats = array_combine($candidates, array_map($this->fileStat(...), $candidates));

        $this->autoPlugins = $this->discoverPlugins($candidates);
        $this->muPlugins = get_mu_plugins();
        $plugins = array_diff_key($this->autoPlugins, $this->muPlugins);
        $rebuild = ! is_array($this->cache['plugins'] ?? null);
        $newPlugins = array_intersect_key(
            array_merge(
                (array) get_site_option('bedrock_autoloader_new_plugins', []),
                $rebuild ? $plugins : array_diff_key($plugins, $this->cache['plugins']),
            ),
            $plugins,
        );
        $this->count = $this->countPluginDirs($plugins);
        $this->cache = [
            'plugins' => $plugins,
            'count' => $this->count,
            // Keep the sizes other servers remembered
            'ignored' => $this->forgetOld(
                $this->rememberIgnored(
                    (array) ($this->cache['ignored'] ?? []),
                    $stats,
                    array_values(array_diff($candidates, array_keys($this->autoPlugins))),
                ),
                $stats,
            ),
        ];

        update_site_option('bedrock_autoloader', $this->cache);
        update_site_option('bedrock_autoloader_new_plugins', $newPlugins);
    }

    /**
     * This accounts for the plugin hooks that would run if the plugins were
     * loaded as usual. Plugins are removed by deletion, so there's no way
     * to deactivate or uninstall.
     */
    public function pluginHooks()
    {
        if (! isset($this->loadedPluginEntryPoints)) {
            return;
        }

        $newPlugins = (array) get_site_option('bedrock_autoloader_new_plugins', []);
        $newPluginsKeys = array_keys($newPlugins);
        foreach ($newPluginsKeys as $plugin_file) {
            if (! in_array($plugin_file, $this->loadedPluginEntryPoints, true)) {
                continue;
            }
            do_action('activate_' . $plugin_file);
            unset($newPlugins[$plugin_file]);
        }
        update_site_option('bedrock_autoloader_new_plugins', $newPlugins);
    }

    /**
     * Check that the plugin file exists, if it doesn't update the cache.
     */
    private function validatePlugins()
    {
        // A malformed cache has no plugins to check; checkCandidates() rebuilds it.
        foreach (array_keys((array) ($this->cache['plugins'] ?? [])) as $plugin_file) {
            if (file_exists($this->muPluginDir . '/' . $plugin_file)) {
                continue;
            }

            $this->updateCache();
            break;
        }
    }

    /**
     * Count unique top-level plugin directories from a plugin map.
     *
     * @param  array  $plugins  Plugin data keyed by relative path
     * @return int Number of unique plugin directories
     */
    private function countPluginDirs(array $plugins)
    {
        $dirs = [];
        foreach (array_keys($plugins) as $entryPoint) {
            $dirs[dirname($entryPoint)] = true;
        }

        return count($dirs);
    }

    /**
     * Look for PHP files in the mu-plugin subdirectories that are neither a
     * cached plugin nor a known file without a plugin header, and read only
     * those. If any of them is a plugin, rebuild the cache; otherwise
     * remember them.
     *
     * Known sizes are added to, not replaced, so servers sharing one database
     * but holding different files (e.g. old and new pods during a rolling
     * deploy) settle after one write each instead of rewriting the cache in turn.
     *
     * A cache written by a version that doesn't record known files is rebuilt
     * once; plugins that were already cached are not treated as new.
     */
    private function checkCandidates()
    {
        if (isset($this->count)) {
            // The cache was already rebuilt during this request.
            return;
        }

        if (! is_array($this->cache['plugins'] ?? null) || ! is_array($this->cache['ignored'] ?? null)) {
            $this->updateCache();

            return;
        }

        $files = array_values(array_diff($this->findCandidates(), array_keys($this->cache['plugins'])));
        $stats = array_combine($files, array_map($this->fileStat(...), $files));
        $unknown = array_keys(array_filter(
            $stats,
            fn ($stat, $file) => ! $this->isKnownSize($file, $stat),
            ARRAY_FILTER_USE_BOTH,
        ));

        if ($unknown === []) {
            return;
        }

        if ($this->discoverPlugins($unknown) !== []) {
            $this->updateCache();

            return;
        }

        $ignored = $this->rememberIgnored($this->cache['ignored'], $stats, $unknown);

        if ($ignored !== $this->cache['ignored']) {
            $this->cache['ignored'] = $this->forgetOld($ignored, $stats);
            update_site_option('bedrock_autoloader', $this->cache);
        }
    }

    /**
     * Whether a file is known to have no plugin header at its current size.
     *
     * @param  array|null  $stat  The file's current stat, see fileStat()
     */
    private function isKnownSize(string $file, ?array $stat): bool
    {
        $sizes = $this->cache['ignored'][$file] ?? null;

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
