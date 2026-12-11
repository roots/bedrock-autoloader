<?php

declare(strict_types=1);

use Roots\Bedrock\Autoloader\Autoloader;

/**
 * Boot in the admin, then let WordPress build the must-use plugins list.
 */
function showMustUsePlugins(string $dir, string $type = 'mustuse'): bool
{
    WordPress::$admin = true;
    (new Autoloader($dir))->boot();

    return apply_filters('show_advanced_plugins', true, $type);
}

describe('boot', function () {
    it('has no side effects until booted', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);

        new Autoloader($dir);

        expect(WordPress::$options)->toBe([]);
        expect(WordPress::$hooks)->toBe([]);
        expect(WordPress::$headerReads)->toBe(0);
    });

    it('returns absolute paths to the plugins in mu-plugin subdirectories, sorted', function () {
        $dir = muPlugins([
            'b-plugin/b-plugin.php' => plugin('B'),
            'a-plugin/a-plugin.php' => plugin('A'),
        ]);

        expect((new Autoloader($dir))->boot())->toBe([
            "{$dir}/a-plugin/a-plugin.php",
            "{$dir}/b-plugin/b-plugin.php",
        ]);
    });

    it('only loads files with a plugin header one level below the mu-plugins directory', function () {
        $dir = muPlugins([
            'a-plugin/a-plugin.php' => plugin('A'),
            'a-plugin/helpers.php' => "<?php\n",
            'a-plugin/includes/nested.php' => plugin('Nested'),
            'a-plugin/readme.txt' => 'Plugin Name: Not PHP',
            'library/library.php' => "<?php\n",
            'top-level.php' => plugin('Top level'),
        ]);

        expect(request($dir)['loaded'])->toBe(['a-plugin/a-plugin.php']);
    });

    it('loads every plugin file in a directory', function () {
        $dir = muPlugins([
            'a-plugin/a-plugin.php' => plugin('A'),
            'a-plugin/extra.php' => plugin('A extra'),
        ]);

        expect(request($dir)['loaded'])->toBe(['a-plugin/a-plugin.php', 'a-plugin/extra.php']);
    });

    it('loads nothing from a missing mu-plugins directory', function () {
        expect(request(sys_get_temp_dir() . '/bedrock-autoloader-missing')['loaded'])->toBe([]);
    });

    it('returns the same list without running again', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);
        WordPress::newRequest();
        $autoloader = new Autoloader($dir);

        $first = $autoloader->boot();
        WordPress::newRequest();
        $second = $autoloader->boot();

        expect($second)->toBe($first);
        expect(WordPress::$headerReads)->toBe(0);
        expect(WordPress::$writes)->toBe([]);
    });
});

describe('cache', function () {
    it('stores plugin data and the number of plugin directories', function () {
        $dir = muPlugins([
            'a-plugin/a-plugin.php' => plugin('A', '1.2.3'),
            'a-plugin/extra.php' => plugin('A extra'),
            'b-plugin/b-plugin.php' => plugin('B'),
            'library/library.php' => "<?php\n",
        ]);

        request($dir);
        $cache = WordPress::$options['bedrock_autoloader'];

        expect(array_keys($cache['plugins']))->toBe([
            'a-plugin/a-plugin.php',
            'a-plugin/extra.php',
            'b-plugin/b-plugin.php',
        ]);
        expect($cache['plugins']['a-plugin/a-plugin.php'])->toMatchArray(['Name' => 'A', 'Version' => '1.2.3']);
        expect($cache['count'])->toBe(2);
    });

    it('is not rewritten while nothing changes', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);

        expect(request($dir)['writes'])->toBe([]);
    });

    it('picks up an added plugin directory', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);

        writeFile($dir, 'b/b.php', plugin('B'));

        expect(request($dir)['loaded'])->toBe(['a/a.php', 'b/b.php']);
        expect(WordPress::$options['bedrock_autoloader']['count'])->toBe(2);
    });

    it('drops a removed plugin directory', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        request($dir);

        removePath("{$dir}/b");

        expect(request($dir)['loaded'])->toBe(['a/a.php']);
        expect(WordPress::$options['bedrock_autoloader']['count'])->toBe(1);
    });

    it('follows a renamed plugin directory', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);

        rename("{$dir}/a", "{$dir}/renamed");

        expect(request($dir)['loaded'])->toBe(['renamed/a.php']);
    });

    it('rebuilds a cache whose count does not match its plugins', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        WordPress::$options['bedrock_autoloader'] = [
            'plugins' => ['a/a.php' => ['Name' => 'A', 'Version' => '1.0.0']],
            'count' => 2,
        ];

        expect(request($dir)['loaded'])->toBe(['a/a.php', 'b/b.php']);
    });

    it('rebuilds a malformed cache', function (mixed $cache) {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        WordPress::$options['bedrock_autoloader'] = $cache;

        expect(request($dir)['loaded'])->toBe(['a/a.php']);
        expect(WordPress::$options['bedrock_autoloader'])->toMatchArray(['count' => 1]);
    })->with([
        'empty array' => [[]],
        'boolean' => [true],
        'null plugins' => [['plugins' => null, 'count' => 0]],
    ]);
});

describe('change detection', function () {
    it('reads no plugin headers while nothing changes', function () {
        $dir = muPlugins([
            'a/a.php' => plugin('A'),
            'b/b.php' => plugin('B'),
            'b/helpers.php' => "<?php\n",
            'top-level.php' => plugin('Top level'),
        ]);
        request($dir);

        $result = request($dir);

        expect($result['loaded'])->toBe(['a/a.php', 'b/b.php']);
        expect($result['headerReads'])->toBe(0);
        expect($result['writes'])->toBe([]);
    });

    it('picks up a new plugin file in an existing directory', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);

        writeFile($dir, 'a/extra.php', plugin('A extra'));
        $result = request($dir);

        expect($result['loaded'])->toBe(['a/a.php', 'a/extra.php']);
        expect($result['activated'])->toBe(['a/extra.php']);
    });

    it('picks up a plugin added in a release swapped in with a symlink', function () {
        // Like Trellis and Capistrano deploys: mu-plugins points into the current release
        $releases = muPlugins([
            'one/a/a.php' => plugin('A'),
            'two/a/a.php' => plugin('A'),
            'two/b/b.php' => plugin('B'),
        ]);
        $dir = "{$releases}/current";
        symlink("{$releases}/one", $dir);
        request($dir);

        // Swapped by another process, so PHP's own path caches aren't cleared
        exec('ln -sfn ' . escapeshellarg("{$releases}/two") . ' ' . escapeshellarg($dir));

        expect(request($dir)['loaded'])->toBe(['a/a.php', 'b/b.php']);
    });

    it('picks up a plugin added while the cache is rebuilt', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);

        // The plugin appears after the directory was listed, while headers are read
        WordPress::$onHeaderRead = function (string $file) use ($dir): void {
            if (str_ends_with($file, '/b/b.php') && ! is_dir("{$dir}/c")) {
                writeFile($dir, 'c/c.php', plugin('C'));
            }
        };

        $first = request($dir);
        $second = request($dir);

        expect($first['loaded'])->toBe(['a/a.php', 'b/b.php']);
        expect($second['loaded'])->toBe(['a/a.php', 'b/b.php', 'c/c.php']);
    });
});

describe('files without a plugin header', function () {
    it('reads a new file without a plugin header once', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);

        writeFile($dir, 'a/helpers.php', "<?php\n");
        $first = request($dir);
        $second = request($dir);

        expect($first['loaded'])->toBe(['a/a.php']);
        expect($first['headerReads'])->toBe(1);
        expect($first['writes'])->toBe(['bedrock_autoloader']);
        expect($second['headerReads'])->toBe(0);
        expect($second['writes'])->toBe([]);
    });

    it('notices a plugin header added to a file it read before', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => "<?php\n"]);
        request($dir);

        writeFile($dir, 'b/b.php', plugin('B'));
        $result = request($dir);

        expect($result['loaded'])->toBe(['a/a.php', 'b/b.php']);
        expect($result['activated'])->toBe(['b/b.php']);
    });

    it('keeps reading a recently modified file until it settles', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);

        // Still being written: no header yet
        writeFile($dir, 'b/b.php', "<?php\n", age: 0);
        $first = request($dir);

        writeFile($dir, 'b/b.php', "<?php\n\n", age: 0);
        $second = request($dir);

        expect($first['writes'])->toBe([]);
        expect($second['headerReads'])->toBe(1);
        expect($second['writes'])->toBe([]);
    });

    it('remembers a file once it has settled', function (int $age, int $laterReads) {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);

        writeFile($dir, 'a/helpers.php', "<?php\n", age: $age);
        request($dir);

        expect(request($dir)['headerReads'])->toBe($laterReads);
    })->with([
        'modified 30 seconds ago' => [30, 1],
        'modified 90 seconds ago' => [90, 0],
        'dated a year ahead' => [-365 * 86_400, 0],
    ]);

    it('does not remember a file that changes while its header is read', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => "<?php\n"]);
        request($dir);
        writeFile($dir, 'b/b.php', str_pad("<?php\n", strlen(plugin('B'))));

        // Replaced by a plugin of the same size, the way rsync does, after the header was read
        WordPress::$onHeaderRead = function (string $file) use ($dir): void {
            if (str_ends_with($file, '/b/b.php')) {
                writeFile($dir, 'b/b.tmp', plugin('B'));
                rename("{$dir}/b/b.tmp", "{$dir}/b/b.php");
                WordPress::$onHeaderRead = null;
            }
        };
        request($dir);

        expect(request($dir)['loaded'])->toBe(['a/a.php', 'b/b.php']);
    });

    it('does not remember a file it cannot read', function () {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root can read any file');
        }

        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        chmod("{$dir}/b/b.php", 0o000);
        request($dir);

        chmod("{$dir}/b/b.php", 0o644);

        expect(request($dir)['loaded'])->toBe(['a/a.php', 'b/b.php']);
    });
});

describe('servers sharing a database', function () {
    it('stops rewriting the cache when servers hold different files', function () {
        // Five servers sharing one database, each with its own version of a file
        $servers = array_map(
            static fn (int $version): string => muPlugins([
                'a/a.php' => plugin('A', "{$version}.0.0"),
                'b/b.php' => plugin('B'),
                'b/uninstall.php' => "<?php\n" . str_repeat("// Version {$version}\n", $version),
            ]),
            range(1, 5),
        );

        array_map(request(...), $servers);
        $later = [...array_map(request(...), $servers), ...array_map(request(...), $servers)];

        foreach ($later as $result) {
            expect($result['loaded'])->toBe(['a/a.php', 'b/b.php']);
            expect($result['headerReads'])->toBe(0);
            expect($result['writes'])->toBe([]);
        }
    });

    it('keeps the sizes other servers remembered when it rebuilds the cache', function () {
        $old = muPlugins(['a/a.php' => plugin('A'), 'a/helpers.php' => "<?php\n"]);
        $new = muPlugins(['a/a.php' => plugin('A'), 'a/helpers.php' => "<?php\n// Version 2\n"]);
        request($old);
        request($new);

        // A plugin is added on both servers; the first to see it rebuilds the cache
        writeFile($old, 'c/c.php', plugin('C'));
        writeFile($new, 'c/c.php', plugin('C'));
        request($new);
        $result = request($old);

        expect($result['loaded'])->toBe(['a/a.php', 'c/c.php']);
        expect($result['headerReads'])->toBe(0);
        expect($result['writes'])->toBe([]);
    });

    it('forgets sizes no server has remembered for an hour', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'a/helpers.php' => "<?php\n"]);
        request($dir);
        $size = filesize("{$dir}/a/helpers.php");
        WordPress::$options['bedrock_autoloader']['ignored']['a/helpers.php'] = [
            $size => time() - 7200,
            1 => time() - 7200,
            2 => time() - 60,
        ];
        WordPress::$options['bedrock_autoloader']['ignored']['gone/gone.php'] = [3 => time() - 7200];

        // Remembering a new file writes the cache, which forgets the old sizes
        writeFile($dir, 'a/compat.php', "<?php\n");
        request($dir);

        expect(WordPress::$options['bedrock_autoloader']['ignored'])->toHaveKeys(['a/helpers.php', 'a/compat.php']);
        expect(array_keys(WordPress::$options['bedrock_autoloader']['ignored']['a/helpers.php']))->toBe([$size, 2]);
        expect(WordPress::$options['bedrock_autoloader']['ignored'])->not->toHaveKey('gone/gone.php');
    });
});

describe('earlier versions', function () {
    it('rebuilds a cache from an earlier version once, without activations', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);

        // As written by a version that doesn't remember files without a plugin header
        unset(WordPress::$options['bedrock_autoloader']['ignored']);

        $first = request($dir);
        $second = request($dir);

        expect($first['loaded'])->toBe(['a/a.php']);
        expect($first['activated'])->toBe([]);
        expect(WordPress::$options['bedrock_autoloader'])->toHaveKey('ignored');
        expect($second['headerReads'])->toBe(0);
    });

    it('keeps the cache readable by earlier versions', function () {
        $dir = muPlugins([
            'a/a.php' => plugin('A'),
            'a/extra.php' => plugin('A extra'),
            'b/b.php' => plugin('B'),
            'b/helpers.php' => "<?php\n",
        ]);
        request($dir);

        // Earlier versions rebuild the cache on every request unless 'count'
        // is the number of plugin directories, and read plugin data from 'plugins'
        expect(WordPress::$options['bedrock_autoloader'])->toMatchArray([
            'plugins' => [
                'a/a.php' => ['Name' => 'A', 'Version' => '1.0.0'],
                'a/extra.php' => ['Name' => 'A extra', 'Version' => '1.0.0'],
                'b/b.php' => ['Name' => 'B', 'Version' => '1.0.0'],
            ],
            'count' => 2,
        ]);
    });
});

describe('bedrock_autoloader_load_plugins filter', function () {
    it('receives the entry points and their plugin data', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        $received = null;

        request($dir, function () use (&$received) {
            add_filter(
                'bedrock_autoloader_load_plugins',
                function (array $plugins, array $data) use (&$received) {
                    $received = [$plugins, array_map(static fn (array $plugin): string => $plugin['Name'], $data)];

                    return $plugins;
                },
                10,
                2,
            );
        });

        expect($received)->toBe([['a/a.php', 'b/b.php'], ['a/a.php' => 'A', 'b/b.php' => 'B']]);
    });

    it('can leave plugins out', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);

        $result = request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (array $plugins): array => ['b/b.php']);
        });

        expect($result['loaded'])->toBe(['b/b.php']);
    });

    it('can change the load order', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);

        $result = request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (array $plugins): array => array_reverse($plugins));
        });

        expect($result['loaded'])->toBe(['b/b.php', 'a/a.php']);
    });

    it('cannot add paths that are not discovered plugins', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);

        $result = request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (array $plugins): array => [
                ...$plugins,
                '../../etc/passwd',
                'library/library.php',
            ]);
        });

        expect($result['loaded'])->toBe(['a/a.php']);
    });

    it('loads nothing when the filter returns something other than an array', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);

        $result = request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (): string => 'not-an-array');
        });

        expect($result['loaded'])->toBe([]);
    });

    it('accepts entry points as Stringable objects', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);

        $result = request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (array $plugins): array => array_map(
                static fn (string $plugin): Stringable => new class($plugin) implements Stringable {
                    public function __construct(
                        private string $plugin,
                    ) {}

                    public function __toString(): string
                    {
                        return $this->plugin;
                    }
                },
                $plugins,
            ));
        });

        expect($result['loaded'])->toBe(['a/a.php']);
        expect($result['activated'])->toBe(['a/a.php']);
    });
});

describe('activation hooks', function () {
    it('fires once for every plugin on the first request', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);

        expect(request($dir)['activated'])->toBe(['a/a.php', 'b/b.php']);
        expect(request($dir)['activated'])->toBe([]);
    });

    it('fires once for a plugin added later', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);

        writeFile($dir, 'b/b.php', plugin('B'));

        expect(request($dir)['activated'])->toBe(['b/b.php']);
        expect(request($dir)['activated'])->toBe([]);
    });

    it('fires under the new name of a renamed plugin directory', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);

        rename("{$dir}/a", "{$dir}/renamed");

        expect(request($dir)['activated'])->toBe(['renamed/a.php']);
    });

    it('waits until a plugin left out by the filter is loaded', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        $withoutA = function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (): array => ['b/b.php']);
        };

        expect(request($dir, $withoutA)['activated'])->toBe(['b/b.php']);
        expect(request($dir, $withoutA)['activated'])->toBe([]);
        expect(request($dir)['activated'])->toBe(['a/a.php']);
    });

    it('is forgotten for a plugin removed before it was loaded', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (): array => ['b/b.php']);
        });

        removePath("{$dir}/a");
        request($dir);

        expect(WordPress::$options['bedrock_autoloader_new_plugins'])->toBe([]);
    });

    it('stay pending for a plugin left out by the filter while the cache is rebuilt', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        $withoutA = function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (
                array $plugins,
            ): array => array_values(array_diff($plugins, ['a/a.php'])));
        };
        request($dir, $withoutA);

        writeFile($dir, 'c/c.php', plugin('C'));

        expect(request($dir, $withoutA)['activated'])->toBe(['c/c.php']);
        expect(request($dir)['activated'])->toBe(['a/a.php']);
    });

    it('fire before other init callbacks', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        $pendingDuringInit = null;

        request($dir, function () use (&$pendingDuringInit) {
            add_action(
                'init',
                function () use (&$pendingDuringInit) {
                    $pendingDuringInit = get_site_option('bedrock_autoloader_new_plugins');
                },
                1,
            );
        });

        expect($pendingDuringInit)->toBe([]);
    });

    it('does not fire unless markLoaded() is called', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        $autoloader = new Autoloader($dir);
        $autoloader->boot();

        do_action('init');
        $autoloader->pluginHooks();

        expect(WordPress::$actions)->toBe(['init']);
        expect(WordPress::$options['bedrock_autoloader_new_plugins'])->toHaveKey('a/a.php');
    });

    it('fires once when markLoaded() is called twice', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        $autoloader = new Autoloader($dir);
        $autoloader->boot();

        $autoloader->markLoaded();
        $autoloader->markLoaded();
        do_action('init');

        expect(WordPress::$actions)->toBe(['init', 'activate_a/a.php']);
    });
});

describe('admin plugin list', function () {
    it('lists autoloaded plugins with an asterisk next to the mu-plugins', function () {
        $dir = muPlugins([
            'a/a.php' => plugin('A'),
            'bedrock-autoloader.php' => plugin('Bedrock Autoloader'),
        ]);

        expect(showMustUsePlugins($dir))->toBeFalse();
        expect(array_column($GLOBALS['plugins']['mustuse'], 'Name'))->toBe(['A *', 'Bedrock Autoloader']);
    });

    it('lists autoloaded plugins after the cache is already built', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        request($dir);
        WordPress::newRequest();

        expect(showMustUsePlugins($dir))->toBeFalse();
        expect(array_column($GLOBALS['plugins']['mustuse'], 'Name'))->toBe(['A *', 'B *']);
    });

    it('uses the network plugins screen on multisite', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        WordPress::$multisite = true;
        WordPress::$screen = 'plugins-network';

        expect(showMustUsePlugins($dir))->toBeFalse();
        expect(array_column($GLOBALS['plugins']['mustuse'], 'Name'))->toBe(['A *']);
    });

    it('leaves other screens, plugin types, and users alone', function (string $screen, string $type, bool $can) {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        WordPress::$screen = $screen;
        WordPress::$canActivatePlugins = $can;

        expect(showMustUsePlugins($dir, $type))->toBeTrue();
        expect($GLOBALS)->not->toHaveKey('plugins');
    })->with([
        'another screen' => ['dashboard', 'mustuse', true],
        'drop-ins' => ['plugins', 'dropins', true],
        'user who cannot activate plugins' => ['plugins', 'mustuse', false],
    ]);

    it('is only hooked in the admin', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);

        (new Autoloader($dir))->boot();

        expect(WordPress::$hooks)->not->toHaveKey('show_advanced_plugins');
    });
});
