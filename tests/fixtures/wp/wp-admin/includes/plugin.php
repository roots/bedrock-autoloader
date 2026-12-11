<?php

declare(strict_types=1);

/**
 * Stand-ins for the functions WordPress defines in wp-admin/includes/plugin.php,
 * which the autoloader requires from ABSPATH. Headers are read from the real
 * files, the way get_file_data() does it.
 */

/**
 * @return array{Name: string, Version: string}
 */
function get_plugin_data(string $plugin_file, bool $markup = true, bool $translate = true): array
{
    WordPress::$headerReads++;

    // WordPress warns and finds no header in a file it can't read.
    if (! is_readable($plugin_file)) {
        return ['Name' => '', 'Version' => ''];
    }

    $contents = str_replace("\r", "\n", (string) file_get_contents($plugin_file, false, null, 0, 8 * 1024));

    if (WordPress::$onHeaderRead) {
        (WordPress::$onHeaderRead)($plugin_file);
    }
    $header = static function (string $name) use ($contents): string {
        if (! preg_match(
            '/^(?:[ \t]*<\?(?:php)?)?[ \t\/*#@]*' . preg_quote($name, '/') . ':(.*)$/mi',
            $contents,
            $match,
        )) {
            return '';
        }

        return trim((string) preg_replace('/\s*(?:\*\/|\?>).*/', '', $match[1]));
    };

    return ['Name' => $header('Plugin Name'), 'Version' => $header('Version')];
}

/**
 * @return array<string, array{Name: string, Version: string}>
 */
function get_mu_plugins(): array
{
    $plugins = [];

    foreach (glob(WordPress::$muPluginDir . '/*.php') ?: [] as $file) {
        $data = get_plugin_data($file, false, false);
        $data['Name'] = $data['Name'] ?: basename($file);
        $plugins[basename($file)] = $data;
    }

    // WordPress ignores the "Silence is golden" stub index.php.
    if (isset($plugins['index.php']) && filesize(WordPress::$muPluginDir . '/index.php') <= 30) {
        unset($plugins['index.php']);
    }

    return $plugins;
}
