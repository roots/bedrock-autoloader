<?php

declare(strict_types=1);

use Roots\Bedrock\Autoloader\Autoloader;

require_once __DIR__ . '/Support/TestDirs.php';
require_once __DIR__ . '/Support/WordPress.php';
require_once __DIR__ . '/Support/FakeWpdb.php';

define('ABSPATH', __DIR__ . '/fixtures/wp/');

/**
 * Create a mu-plugins directory with the given files, keyed by relative path.
 *
 * @param array<string, string> $files
 */
function muPlugins(array $files = []): string
{
    $dir = sys_get_temp_dir() . '/bedrock-autoloader-test-' . bin2hex(random_bytes(6));
    mkdir($dir);
    TestDirs::$dirs[] = $dir;
    WordPress::$muPluginDir = $dir;

    foreach ($files as $path => $contents) {
        writeFile($dir, $path, $contents);
    }

    return $dir;
}

/**
 * Write a file dated $age seconds ago. The default is old enough for the
 * autoloader to treat it as settled rather than possibly still being written.
 */
function writeFile(string $dir, string $path, string $contents, int $age = 3600): void
{
    if (! is_dir(dirname("{$dir}/{$path}"))) {
        mkdir(dirname("{$dir}/{$path}"), 0o777, true);
    }

    file_put_contents("{$dir}/{$path}", $contents);
    touch("{$dir}/{$path}", time() - $age);
    clearstatcache();
}

function removePath(string $path): void
{
    if (is_file($path)) {
        unlink($path);

        return;
    }

    array_map(removePath(...), glob("{$path}/*") ?: []);
    rmdir($path);
}

/**
 * The contents of a PHP file with a plugin header.
 */
function plugin(string $name, string $version = '1.0.0'): string
{
    return "<?php\n\n/**\n * Plugin Name: {$name}\n * Version: {$version}\n */\n";
}

/**
 * Simulate one request the way the Bedrock bootstrap mu-plugin runs the
 * autoloader: boot, include the returned files, mark them loaded, then run
 * init (where activation hooks fire).
 *
 * @param (callable(): void)|null $beforeBoot Register filters before booting
 * @return array{loaded: array<int, string>, activated: array<int, string>, headerReads: int, optionReads: array<int, string>, writes: array<int, string>}
 */
function request(string $dir, ?callable $beforeBoot = null): array
{
    WordPress::newRequest();

    if ($beforeBoot) {
        $beforeBoot();
    }

    $autoloader = new Autoloader($dir);
    $loaded = $autoloader->boot();

    foreach ($loaded as $file) {
        include_once $file;
    }

    $autoloader->markLoaded();

    do_action('init');

    return [
        'loaded' => array_map(static fn (string $path): string => substr($path, strlen($dir) + 1), $loaded),
        'activated' => array_values(array_map(
            static fn (string $action): string => substr($action, strlen('activate_')),
            array_filter(WordPress::$actions, static fn (string $action): bool => str_starts_with(
                $action,
                'activate_',
            )),
        )),
        'headerReads' => WordPress::$headerReads,
        'optionReads' => WordPress::$optionReads,
        'writes' => WordPress::$writes,
    ];
}

/**
 * Move the times stored in the cache back, as if that much time had passed.
 */
function passTime(int $seconds): void
{
    $cache = &WordPress::$options['bedrock_autoloader'];
    $cache['seen'] = array_map(static fn (int $time): int => $time - $seconds, $cache['seen']);
    foreach (['sizes', 'ignored'] as $key) {
        $cache[$key] = array_map(static fn (array $sizes): array => array_map(
            static fn (int $time): int => $time - $seconds,
            $sizes,
        ), $cache[$key]);
    }
}

/**
 * Run a request on another server in the middle of this one: it shares the
 * database, but not this request's hooks or cached options.
 */
function onAnotherServer(callable $request): mixed
{
    $state = [
        WordPress::$hooks,
        WordPress::$objectCache,
        WordPress::$actions,
        WordPress::$writes,
        WordPress::$headerReads,
        WordPress::$optionReads,
        WordPress::$onHeaderRead,
        WordPress::$onDatabaseRead,
        WordPress::$beforeDatabaseWrite,
    ];
    WordPress::$onHeaderRead = null;
    WordPress::$onDatabaseRead = null;
    WordPress::$beforeDatabaseWrite = null;

    try {
        return $request();
    } finally {
        // A persistent object cache is shared with the other server
        $state[1] = WordPress::$persistentObjectCache ? WordPress::$objectCache : $state[1];
        [
            WordPress::$hooks,
            WordPress::$objectCache,
            WordPress::$actions,
            WordPress::$writes,
            WordPress::$headerReads,
            WordPress::$optionReads,
            WordPress::$onHeaderRead,
            WordPress::$onDatabaseRead,
            WordPress::$beforeDatabaseWrite,
        ] = $state;
    }
}

uses()->beforeEach(function (): void {
    WordPress::reset();
})->afterEach(function (): void {
    TestDirs::cleanup();
})->in(__DIR__);
