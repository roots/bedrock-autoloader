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

describe('mu-plugins directory', function () {
    it('finds plugins in a directory whose path has glob wildcards in it', function () {
        $dir = muPlugins([]) . '/release [1] *?';
        mkdir($dir);
        writeFile($dir, 'a/a.php', plugin('A'));
        // Would match "release [1] *?" too if the wildcards weren't taken literally
        writeFile(dirname($dir), 'release 1 x!/b/b.php', plugin('B'));

        expect(request($dir)['loaded'])->toBe(['a/a.php']);
    });

    it('finds plugins in a directory whose path has a backslash in it', function () {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Windows paths use backslashes as separators');
        }

        $dir = muPlugins([]) . '/a\\b';
        mkdir($dir);
        writeFile($dir, 'a/a.php', plugin('A'));
        writeFile(dirname($dir), 'ab/b/b.php', plugin('B'));

        expect(request($dir)['loaded'])->toBe(['a/a.php']);
    });

    it('finds plugins in a directory whose parent can be entered but not listed', function () {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root can list any directory');
        }

        // Taken as a pattern, "release*" can only be matched by listing $base
        $base = muPlugins([]);
        $dir = "{$base}/release*/mu-plugins";
        mkdir($dir, recursive: true);
        writeFile($dir, 'a/a.php', plugin('A'));
        chmod($base, 0o311);

        try {
            expect(request($dir)['loaded'])->toBe(['a/a.php']);
        } finally {
            chmod($base, 0o755);
        }
    });
});

describe('cache', function () {
    it('does not go back to the database for a file that keeps changing', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'a/debug.log.php' => "<?php\n"]);
        request($dir);
        writeFile($dir, 'a/debug.log.php', "<?php\n// more\n", age: 0);

        $result = request($dir);

        expect($result['headerReads'])->toBe(1);
        expect($result['optionReads'])->toBe(['alloptions']);
    });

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

    it('stops loading a removed plugin directory at once and drops it after a day', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        request($dir);

        removePath("{$dir}/b");
        expect(request($dir)['loaded'])->toBe(['a/a.php']);

        passTime(86_400);
        request($dir);

        expect(array_keys(WordPress::$options['bedrock_autoloader']['plugins']))->toBe(['a/a.php']);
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
});

describe('malformed caches', function () {
    it('rebuilds a malformed cache', function (mixed $cache) {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        WordPress::$options['bedrock_autoloader'] = $cache;

        expect(request($dir)['loaded'])->toBe(['a/a.php']);
        expect(WordPress::$options['bedrock_autoloader'])->toMatchArray(['count' => 1]);
    })->with([
        'empty array' => [[]],
        'boolean' => [true],
        'string' => ['a:1:{'],
        'object' => [(object) ['plugins' => []]],
        'only a count' => [['count' => 1]],
        'objects for times' => [[
            'plugins' => ['a/a.php' => ['Name' => 'A']],
            'seen' => ['a/a.php' => new stdClass()],
            'sizes' => ['a/a.php' => [1 => new stdClass()]],
            'ignored' => ['a/b.php' => [1 => [2]]],
        ]],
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

    it('stops loading a file whose plugin header is removed', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        request($dir);

        // The plugin moves its header to a new main file and keeps the old one as a helper
        writeFile($dir, 'b/b.php', "<?php\n");
        writeFile($dir, 'b/main.php', plugin('B'));

        expect(request($dir)['loaded'])->toBe(['a/a.php', 'b/main.php']);
        expect(request($dir)['loaded'])->toBe(['a/a.php', 'b/main.php']);
    });

    it('loads plugins in order when one is added that sorts first', function () {
        $dir = muPlugins(['b/b.php' => plugin('B')]);
        request($dir);

        writeFile($dir, 'a/a.php', plugin('A'));

        expect(request($dir)['loaded'])->toBe(['a/a.php', 'b/b.php']);
        expect(request($dir)['loaded'])->toBe(['a/a.php', 'b/b.php']);
        expect(array_keys(WordPress::$options['bedrock_autoloader']['seen']))->toBe(['a/a.php', 'b/b.php']);
    });

    it('updates the plugin data when a plugin file changes', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);

        writeFile($dir, 'a/a.php', plugin('A', '10.0.0'));
        $result = request($dir);

        expect(WordPress::$options['bedrock_autoloader']['plugins']['a/a.php']['Version'])->toBe('10.0.0');
        expect($result['activated'])->toBe([]);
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

describe('servers writing at the same time', function () {
    it('keeps the plugins of another server that wrote the first cache meanwhile', function (bool $multisite) {
        WordPress::$multisite = $multisite;
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        $other = muPlugins(['b/b.php' => plugin('B')]);
        $otherResult = null;

        WordPress::$onHeaderRead = function () use ($other, &$otherResult): void {
            WordPress::$onHeaderRead = null;
            $otherResult = onAnotherServer(static fn (): array => request($other));
        };
        $result = request($dir);

        expect(array_keys(WordPress::$options['bedrock_autoloader']['plugins']))->toBe(['a/a.php', 'b/b.php']);
        expect($result['activated'])->toBe(['a/a.php']);
        expect($otherResult['activated'])->toBe(['b/b.php']);
    })->with(['single site' => [false], 'multisite' => [true]]);

    it('fires once when two servers find a new plugin at the same time', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        $other = muPlugins(['a/a.php' => plugin('A'), 'n/n.php' => plugin('N')]);
        request($dir);
        writeFile($dir, 'n/n.php', plugin('N'));
        $otherResult = null;

        WordPress::$onHeaderRead = function () use ($other, &$otherResult): void {
            WordPress::$onHeaderRead = null;
            $otherResult = onAnotherServer(static fn (): array => request($other));
        };
        $result = request($dir);

        expect($otherResult['activated'])->toBe(['n/n.php']);
        expect($result['activated'])->toBe([]);
    });

    it('does not fire again for a plugin an earlier version drops from the cache meanwhile', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'n/n.php' => plugin('N')]);
        request($dir);
        writeFile($dir, 'a/helpers.php', "<?php\n");

        WordPress::$onHeaderRead = function (): void {
            WordPress::$onHeaderRead = null;
            // A server running an earlier version, without the plugin, rebuilds the cache
            WordPress::$options['bedrock_autoloader'] = [
                'plugins' => ['a/a.php' => ['Name' => 'A']],
                'count' => 1,
            ];
        };
        $result = request($dir);

        expect($result['activated'])->toBe([]);
        expect(array_keys(WordPress::$options['bedrock_autoloader']['plugins']))->toBe(['a/a.php', 'n/n.php']);
    });
});

describe('servers writing the same cache at once', function () {
    it('fires an activation on only one of two servers claiming it at once', function (bool $multisite) {
        WordPress::$multisite = $multisite;
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (): array => []);
        });
        $other = null;

        // The other server claims it after this one read the pending list, just before it writes
        $result = request($dir, function () use ($dir, &$other) {
            add_action(
                'init',
                function () use ($dir, &$other): void {
                    WordPress::$beforeDatabaseWrite = function () use ($dir, &$other): void {
                        WordPress::$beforeDatabaseWrite = null;
                        $other = onAnotherServer(static fn (): array => request($dir));
                    };
                },
                -1,
            );
        });

        expect($other['activated'])->toBe(['a/a.php']);
        expect($result['activated'])->toBe([]);
    })->with(['single site' => [false], 'multisite' => [true]]);

    it('keeps what another server writes between this one reading and writing', function (bool $multisite) {
        WordPress::$multisite = $multisite;
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        $other = muPlugins(['a/a.php' => plugin('A'), 'n/n.php' => plugin('N')]);
        request($dir);
        writeFile($dir, 'a/helpers.php', "<?php\n");
        $otherResult = null;

        WordPress::$onDatabaseRead = function () use ($other, &$otherResult): void {
            WordPress::$onDatabaseRead = null;
            $otherResult = onAnotherServer(static fn (): array => request($other));
        };
        $result = request($dir);

        expect(array_keys(WordPress::$options['bedrock_autoloader']['plugins']))->toBe(['a/a.php', 'n/n.php']);
        expect(WordPress::$options['bedrock_autoloader']['ignored'])->toHaveKey('a/helpers.php');
        expect($otherResult['activated'])->toBe(['n/n.php']);
        expect($result['activated'])->toBe([]);
    })->with(['single site' => [false], 'multisite' => [true]]);
});

describe('servers writing the same cache at once, retrying', function () {
    it('fires an activation despite another server writing something else meanwhile', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (): array => []);
        });

        $result = request($dir, function () {
            add_action(
                'init',
                function (): void {
                    WordPress::$onDatabaseRead = function (): void {
                        WordPress::$onDatabaseRead = null;
                        WordPress::$options['bedrock_autoloader']['seen']['x/x.php'] = time();
                    };
                },
                -1,
            );
        });

        expect($result['activated'])->toBe(['a/a.php']);
        expect(WordPress::$options['bedrock_autoloader']['seen'])->toHaveKey('x/x.php');
    });

    it('keeps a new plugin pending when another server writes first', function (bool $multisite) {
        WordPress::$multisite = $multisite;
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);
        writeFile($dir, 'n/n.php', plugin('N'));

        $result = request($dir, function () {
            WordPress::$beforeDatabaseWrite = function (): void {
                WordPress::$beforeDatabaseWrite = null;
                WordPress::$options['bedrock_autoloader']['seen']['x/x.php'] = time();
            };
        });

        expect($result['activated'])->toBe(['n/n.php']);
    })->with(['single site' => [false], 'multisite' => [true]]);

    it('fires an activation when its write updates duplicate rows', function () {
        WordPress::$multisite = true;
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (): array => []);
        });
        $GLOBALS['wpdb']->rows = 2;

        expect(request($dir)['activated'])->toBe(['a/a.php']);
    });

    it('neither retries nor fires an activation when the database refuses the write', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (): array => []);
        });
        $GLOBALS['wpdb']->refuseUpdates = true;
        $GLOBALS['wpdb']->updates = 0;

        $result = request($dir);

        expect($result['activated'])->toBe([]);
        expect($GLOBALS['wpdb']->updates)->toBe(1);
    });

    it('does not retry a save the database refuses', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);
        writeFile($dir, 'n/n.php', plugin('N'));
        $GLOBALS['wpdb']->refuseUpdates = true;
        $GLOBALS['wpdb']->updates = 0;

        request($dir);

        expect($GLOBALS['wpdb']->updates)->toBe(1);
    });

    it('gives up writing after a few tries and writes on a later request', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);
        writeFile($dir, 'a/helpers.php', "<?php\n");

        // Another server writes every time this one reads
        WordPress::$onDatabaseRead = function (string $option): void {
            if ($option === 'bedrock_autoloader') {
                WordPress::$options['bedrock_autoloader']['seen']['x/x.php'] = time() + random_int(1, 1_000_000);
            }
        };
        $result = request($dir);
        WordPress::$onDatabaseRead = null;

        expect($result['writes'])->toBe([]);
        expect(array_count_values($result['optionReads'])['bedrock_autoloader'])->toBe(3);
        expect(request($dir)['writes'])->toBe(['bedrock_autoloader']);
        expect(WordPress::$options['bedrock_autoloader']['ignored'])->toHaveKey('a/helpers.php');
    });
});

describe('servers sharing a persistent object cache', function () {
    it('drops the cached copy it wrote over from a persistent object cache', function (bool $multisite) {
        WordPress::$multisite = $multisite;
        WordPress::$persistentObjectCache = true;
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);
        writeFile($dir, 'n/n.php', plugin('N'));

        $added = request($dir);
        $later = request($dir);

        expect($added['activated'])->toBe(['n/n.php']);
        expect($later['loaded'])->toBe(['a/a.php', 'n/n.php']);
        expect($later['headerReads'])->toBe(0);
        expect($later['writes'])->toBe([]);
    })->with(['single site' => [false], 'multisite' => [true]]);

    it('heals a stale copy in a persistent object cache', function (bool $multisite, Closure $putBack) {
        WordPress::$multisite = $multisite;
        WordPress::$persistentObjectCache = true;
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);
        $stale = WordPress::$options['bedrock_autoloader'];
        writeFile($dir, 'n/n.php', plugin('N'));
        request($dir);

        // A core write of another option can put back a copy read before this one was written
        $putBack($stale);

        request($dir);
        $later = request($dir);

        expect($later['headerReads'])->toBe(0);
        expect($later['writes'])->toBe([]);
    })->with([
        'single site' => [
            false,
            static function (array $stale): void {
                WordPress::$objectCache['options|alloptions']['bedrock_autoloader'] = $stale;
            },
        ],
        'multisite' => [
            true,
            static function (array $stale): void {
                WordPress::$objectCache['site-options|1:bedrock_autoloader'] = $stale;
            },
        ],
    ]);
});

describe('servers with different plugins', function () {
    it('loads only the plugins each server has when a deploy adds one', function () {
        $old = muPlugins(['a/a.php' => plugin('A')]);
        request($old);
        $new = muPlugins(['a/a.php' => plugin('A'), 'n/n.php' => plugin('N')]);

        $first = [request($new), request($old)];
        $later = [request($new), request($old), request($new), request($old)];

        expect(array_column($later, 'loaded'))->toBe([
            ['a/a.php', 'n/n.php'],
            ['a/a.php'],
            ['a/a.php', 'n/n.php'],
            ['a/a.php'],
        ]);
        expect(array_merge(...array_column([...$first, ...$later], 'activated')))->toBe(['n/n.php']);
        expect(array_merge(...array_column($later, 'writes')))->toBe([]);
        expect(array_sum(array_column($later, 'headerReads')))->toBe(0);
    });

    it('keeps loading a plugin on the servers that still have it while a deploy removes it', function () {
        $old = muPlugins(['a/a.php' => plugin('A'), 'r/r.php' => plugin('R')]);
        request($old);
        $new = muPlugins(['a/a.php' => plugin('A')]);

        request($new);
        $later = [request($old), request($new), request($old), request($new)];

        expect(array_column($later, 'loaded'))->toBe([
            ['a/a.php', 'r/r.php'],
            ['a/a.php'],
            ['a/a.php', 'r/r.php'],
            ['a/a.php'],
        ]);
        expect(array_merge(...array_column($later, 'activated')))->toBe([]);
        expect(array_merge(...array_column($later, 'writes')))->toBe([]);
    });

    it('fires once for a plugin directory a deploy renames', function () {
        $old = muPlugins(['a/a.php' => plugin('A')]);
        request($old);
        $new = muPlugins(['renamed/a.php' => plugin('A')]);

        $results = [request($new), request($old), request($new), request($old)];

        expect(array_column($results, 'loaded'))->toBe([
            ['renamed/a.php'],
            ['a/a.php'],
            ['renamed/a.php'],
            ['a/a.php'],
        ]);
        expect(array_merge(...array_column($results, 'activated')))->toBe(['renamed/a.php']);
    });

    it('loads a file as a plugin only on the servers where it has a header', function () {
        $old = muPlugins(['a/a.php' => plugin('A'), 'a/helpers.php' => "<?php\n"]);
        $new = muPlugins(['a/a.php' => plugin('A'), 'a/helpers.php' => plugin('A helpers')]);
        request($old);
        request($new);

        expect(request($old)['loaded'])->toBe(['a/a.php']);
        expect(request($new)['loaded'])->toBe(['a/a.php', 'a/helpers.php']);
    });

    it('keeps a plugin another server added while this one was writing', function (bool $multisite) {
        WordPress::$multisite = $multisite;
        $old = muPlugins(['a/a.php' => plugin('A')]);
        $new = muPlugins(['a/a.php' => plugin('A'), 'n/n.php' => plugin('N')]);
        request($old);
        writeFile($old, 'a/helpers.php', "<?php\n");

        // The new server adds a plugin after the old one read the cache, before it writes
        $added = null;
        WordPress::$onHeaderRead = function () use ($new, &$added): void {
            $added = onAnotherServer(static fn (): array => request($new));
        };
        request($old);
        $later = request($new);

        expect($added['activated'])->toBe(['n/n.php']);
        expect($later['activated'])->toBe([]);
        expect($later['headerReads'])->toBe(0);
    })->with(['single site' => [false], 'multisite' => [true]]);

    it('reports the plugins it has about twice a day', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);

        passTime(43_200);

        expect(request($dir)['writes'])->toBe(['bedrock_autoloader']);
        expect(request($dir)['optionReads'])->toBe(['alloptions']);
    });
});

describe('option storage', function () {
    it('is autoloaded on single site, so a request makes no query of its own', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);

        $result = request($dir);

        expect(WordPress::$autoload['bedrock_autoloader'])->toBeTrue();
        expect($result['optionReads'])->toBe(['alloptions']);
        expect($result['writes'])->toBe([]);
    });

    it('is read with one query on multisite', function () {
        WordPress::$multisite = true;
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);

        $result = request($dir);

        expect($result['optionReads'])->toBe(['bedrock_autoloader']);
        expect($result['writes'])->toBe([]);
    });

    it('moves a cache from the previous version into the new format once', function (bool $multisite) {
        WordPress::$multisite = $multisite;
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        request($dir);
        // The previous version kept pending activations in an option of their own
        $cache = WordPress::$options['bedrock_autoloader'];
        unset($cache['new']);
        WordPress::$options['bedrock_autoloader'] = $cache;
        WordPress::$autoload['bedrock_autoloader'] = false;
        WordPress::$options['bedrock_autoloader_new_plugins'] = ['b/b.php' => ['Name' => 'B']];

        $result = request($dir);

        // Moved, then the pending activation is claimed
        expect($result['writes'])->toBe([
            'bedrock_autoloader',
            'bedrock_autoloader_new_plugins',
            'bedrock_autoloader',
            'bedrock_autoloader_new_plugins',
        ]);
        expect($result['activated'])->toBe(['b/b.php']);
        expect($result['headerReads'])->toBe(0);
        expect(WordPress::$options['bedrock_autoloader_new_plugins'])->toBe([]);
        expect(WordPress::$autoload['bedrock_autoloader'])->toBe(! $multisite);
        expect(request($dir)['writes'])->toBe([]);
    })->with(['single site' => [false], 'multisite' => [true]]);

    it('keeps another server\'s plugin while moving a cache from the previous version', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);
        $cache = WordPress::$options['bedrock_autoloader'];
        unset($cache['new']);
        WordPress::$options['bedrock_autoloader'] = $cache;
        WordPress::$autoload['bedrock_autoloader'] = false;
        writeFile($dir, 'n/n.php', plugin('N'));

        WordPress::$onHeaderRead = function (): void {
            WordPress::$onHeaderRead = null;
            WordPress::$options['bedrock_autoloader']['plugins']['x/x.php'] = ['Name' => 'X'];
            WordPress::$options['bedrock_autoloader']['seen']['x/x.php'] = time();
        };
        request($dir);

        expect(array_keys(WordPress::$options['bedrock_autoloader']['plugins']))->toBe([
            'a/a.php',
            'n/n.php',
            'x/x.php',
        ]);
    });

    it('keeps pending activations from the previous version that are still filtered out', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        request($dir);
        $cache = WordPress::$options['bedrock_autoloader'];
        unset($cache['new']);
        WordPress::$options['bedrock_autoloader'] = $cache;
        WordPress::$options['bedrock_autoloader_new_plugins'] = ['b/b.php' => ['Name' => 'B']];

        request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (): array => ['a/a.php']);
        });

        expect(WordPress::$options['bedrock_autoloader']['new'])->toBe(['b/b.php']);
        expect(request($dir)['activated'])->toBe(['b/b.php']);
    });
});

describe('pending activations', function () {
    it('keeps pending activations in order', function () {
        $dir = muPlugins(['b/b.php' => plugin('B')]);
        $withoutB = function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (): array => []);
        };
        request($dir, $withoutB);
        writeFile($dir, 'a/a.php', plugin('A'));

        request($dir, $withoutB);

        expect(WordPress::$options['bedrock_autoloader']['new'])->toBe(['a/a.php', 'b/b.php']);
    });

    it('ignores malformed pending activations', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);
        WordPress::$options['bedrock_autoloader']['new'] = [['a/a.php'], 5, 'a/a.php', 'a/a.php'];
        unset(WordPress::$options['bedrock_autoloader_new_plugins']);

        expect(request($dir)['activated'])->toBe(['a/a.php']);
        expect(WordPress::$options['bedrock_autoloader']['new'])->toBe([]);
    });
});

describe('servers running the previous version', function () {
    it('keeps a pending activation when one of them rewrites the cache', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (): array => ['a/a.php']);
        });
        // The previous version writes the cache without pending activations
        unset(WordPress::$options['bedrock_autoloader']['new']);

        expect(request($dir)['activated'])->toBe(['b/b.php']);
        expect(request($dir)['activated'])->toBe([]);
    });

    it('fires a pending activation even when their option has not caught up with the cache', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (): array => ['a/a.php']);
        });
        // Another server has written the cache, but not their option yet
        WordPress::$options['bedrock_autoloader_new_plugins'] = [];

        expect(request($dir)['activated'])->toBe(['b/b.php']);
    });

    it('reads their option again when one of them rewrites the cache twice in a request', function (bool $multisite) {
        WordPress::$multisite = $multisite;
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (): array => ['a/a.php']);
        });
        unset(WordPress::$options['bedrock_autoloader']['new']);
        writeFile($dir, 'a/helpers.php', "<?php\n");

        // After this server moved the cache over, one of them fires the activation and rewrites the cache
        $result = request($dir, function () {
            add_action(
                'init',
                function (): void {
                    unset(WordPress::$options['bedrock_autoloader']['new']);
                    WordPress::$options['bedrock_autoloader_new_plugins'] = [];
                },
                -1,
            );
        });

        expect($result['activated'])->toBe([]);
    })->with(['single site' => [false], 'multisite' => [true]]);

    it('keeps their option in step, so rolling back to it fires nothing again', function (bool $multisite) {
        WordPress::$multisite = $multisite;
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (): array => ['a/a.php']);
        });

        expect(array_keys(WordPress::$options['bedrock_autoloader_new_plugins']))->toBe(['b/b.php']);
        expect(WordPress::$options['bedrock_autoloader_new_plugins']['b/b.php']['Name'])->toBe('B');

        request($dir);

        expect(WordPress::$options['bedrock_autoloader_new_plugins'])->toBe([]);
    })->with(['single site' => [false], 'multisite' => [true]]);
});

describe('servers running the previous version at the same time', function () {
    it('keeps their option in step when one of them writes the same value meanwhile', function (bool $multisite) {
        WordPress::$multisite = $multisite;
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);
        writeFile($dir, 'n/n.php', plugin('N'));

        // Another server writes the same pending activation to it just before this one does,
        // so this one's write changes nothing in the database
        $result = request($dir, function () {
            WordPress::$beforeDatabaseWrite = function (string $option): void {
                if ($option !== 'bedrock_autoloader_new_plugins') {
                    return;
                }

                WordPress::$beforeDatabaseWrite = null;
                WordPress::$options[$option] = array_intersect_key(
                    WordPress::$options['bedrock_autoloader']['plugins'],
                    ['n/n.php' => true],
                );
            };
        });

        expect($result['activated'])->toBe(['n/n.php']);
        expect(WordPress::$options['bedrock_autoloader_new_plugins'])->toBe([]);
    })->with(['single site' => [false], 'multisite' => [true]]);
});

describe('earlier versions', function () {
    it('reads the header of a plugin file whose plugin data is missing from the cache', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        request($dir);
        unset(WordPress::$options['bedrock_autoloader']['plugins']['b/b.php']);

        $result = request($dir);

        expect($result['loaded'])->toBe(['a/a.php', 'b/b.php']);
        expect(WordPress::$options['bedrock_autoloader']['plugins']['b/b.php']['Name'])->toBe('B');
    });

    it('repairs malformed remembered sizes', function (string $key, mixed $value) {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B'), 'c/c.php' => "<?php\n"]);
        request($dir);
        WordPress::$options['bedrock_autoloader'][$key]['b/b.php'] = $value;
        WordPress::$options['bedrock_autoloader'][$key]['c/c.php'] = $value;
        // Both files change, so their sizes are dropped from the other part of the cache
        writeFile($dir, 'b/b.php', "<?php\n// no longer a plugin\n");
        writeFile($dir, 'c/c.php', plugin('C'));

        expect(request($dir)['loaded'])->toBe(['a/a.php', 'c/c.php']);
        expect(request($dir)['writes'])->toBe([]);
    })->with([
        'sizes as a string' => ['sizes', 'abc'],
        'sizes as a number' => ['sizes', 5],
        'ignored as a string' => ['ignored', 'abc'],
        'ignored as true' => ['ignored', true],
    ]);

    it('rebuilds a cache from an earlier version once, without activations', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);

        // As written by v2.0.0-beta.1, which only stores plugins and count
        unset(WordPress::$options['bedrock_autoloader']['ignored'], WordPress::$options['bedrock_autoloader']['seen']);

        $first = request($dir);
        $second = request($dir);

        expect($first['loaded'])->toBe(['a/a.php']);
        expect($first['activated'])->toBe([]);
        expect(WordPress::$options['bedrock_autoloader'])->toHaveKey('ignored');
        expect($second['headerReads'])->toBe(0);
    });

    it('drops a plugin from an earlier version\'s cache a day after no server has it', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        WordPress::$options['bedrock_autoloader'] = [
            'plugins' => [
                'a/a.php' => ['Name' => 'A', 'Version' => '1.0.0'],
                'gone/gone.php' => ['Name' => 'Gone', 'Version' => '1.0.0'],
            ],
            'count' => 2,
        ];
        request($dir);

        passTime(86_400);
        request($dir);

        expect(array_keys(WordPress::$options['bedrock_autoloader']['plugins']))->toBe(['a/a.php']);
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
    it('gets only the plugins this server has', function () {
        $old = muPlugins(['a/a.php' => plugin('A')]);
        $new = muPlugins(['a/a.php' => plugin('A'), 'n/n.php' => plugin('N')]);
        request($new);
        $received = null;

        request($old, function () use (&$received) {
            add_filter(
                'bedrock_autoloader_load_plugins',
                function (array $plugins, array $data) use (&$received) {
                    $received = [$plugins, array_keys($data)];

                    return $plugins;
                },
                10,
                2,
            );
        });

        expect($received)->toBe([['a/a.php'], ['a/a.php']]);
    });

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
    it('fires for a plugin added in the last minute', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);
        writeFile($dir, 'n/n.php', plugin('N'), age: 0);

        $result = request($dir);

        expect($result['loaded'])->toBe(['a/a.php', 'n/n.php']);
        expect($result['activated'])->toBe(['n/n.php']);
        expect(request($dir)['activated'])->toBe([]);
    });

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
                    $pendingDuringInit = WordPress::$options['bedrock_autoloader']['new'];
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
        expect(WordPress::$options['bedrock_autoloader']['new'])->toBe(['a/a.php']);
    });

    it('fires nothing when markLoaded() is called without boot()', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (): array => []);
        });
        WordPress::newRequest();

        (new Autoloader($dir))->markLoaded();
        do_action('init');

        expect(WordPress::$actions)->toBe(['init']);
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

describe('activation hooks as plugins come and go', function () {
    it('is forgotten when a plugin removed before it was loaded is dropped', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        request($dir, function () {
            add_filter('bedrock_autoloader_load_plugins', static fn (): array => ['b/b.php']);
        });

        removePath("{$dir}/a");
        request($dir);
        passTime(86_400);
        request($dir);

        expect(WordPress::$options['bedrock_autoloader']['new'])->toBe([]);
    });

    it('fires again for a plugin that comes back after a day', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        request($dir);

        removePath("{$dir}/b");
        request($dir);
        passTime(86_400);
        request($dir);
        writeFile($dir, 'b/b.php', plugin('B'));

        expect(request($dir)['activated'])->toBe(['b/b.php']);
    });

    it('does not fire again for a plugin that comes back within a day', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        request($dir);

        removePath("{$dir}/b");
        request($dir);
        writeFile($dir, 'b/b.php', plugin('B'));

        expect(request($dir)['activated'])->toBe([]);
    });

    it('is claimed before it fires, so no other server fires it too', function (bool $multisite) {
        WordPress::$multisite = $multisite;
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        $other = null;

        $result = request($dir, function () use ($dir, &$other) {
            add_action('activate_a/a.php', function () use ($dir, &$other): void {
                $other = onAnotherServer(static fn (): array => request($dir));
            });
        });

        expect($result['activated'])->toBe(['a/a.php']);
        expect($other['activated'])->toBe([]);
    })->with(['single site' => [false], 'multisite' => [true]]);

    it('does not fire when another server has already fired it', function (bool $multisite) {
        WordPress::$multisite = $multisite;
        $dir = muPlugins(['a/a.php' => plugin('A')]);

        $result = request($dir, function () {
            // Another server claims the activation after this request read the pending list
            add_action(
                'init',
                function (): void {
                    WordPress::$options['bedrock_autoloader']['new'] = [];
                },
                -1,
            );
        });

        expect($result['activated'])->toBe([]);
    })->with(['single site' => [false], 'multisite' => [true]]);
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

    it('leaves other screens, plugin types, and users alone', function (?string $screen, string $type, bool $can) {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        WordPress::$screen = $screen;
        WordPress::$canActivatePlugins = $can;

        expect(showMustUsePlugins($dir, $type))->toBeTrue();
        expect($GLOBALS)->not->toHaveKey('plugins');
    })->with([
        'another screen' => ['dashboard', 'mustuse', true],
        'no current screen' => [null, 'mustuse', true],
        'drop-ins' => ['plugins', 'dropins', true],
        'user who cannot activate plugins' => ['plugins', 'mustuse', false],
    ]);

    it('stops loading a file whose header is removed without changing its size, once the list is shown', function () {
        $dir = muPlugins(['a/a.php' => plugin('A'), 'b/b.php' => plugin('B')]);
        request($dir);
        writeFile($dir, 'b/b.php', str_pad("<?php\n", strlen(plugin('B'))));
        WordPress::newRequest();

        showMustUsePlugins($dir);

        expect(array_column($GLOBALS['plugins']['mustuse'], 'Name'))->toBe(['A *']);
        expect(request($dir)['loaded'])->toBe(['a/a.php']);
    });

    it('does not write the cache when the list shows nothing new', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);
        request($dir);
        passTime(3600);
        WordPress::newRequest();

        showMustUsePlugins($dir);

        expect(WordPress::$writes)->toBe([]);
    });

    it('is only hooked in the admin', function () {
        $dir = muPlugins(['a/a.php' => plugin('A')]);

        (new Autoloader($dir))->boot();

        expect(WordPress::$hooks)->not->toHaveKey('show_advanced_plugins');
    });
});
