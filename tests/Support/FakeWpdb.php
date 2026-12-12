<?php

declare(strict_types=1);

/**
 * The queries the autoloader runs on the options and sitemeta tables, run
 * against WordPress::$options as the database. Like the database, it knows
 * nothing of the object cache.
 */
final class FakeWpdb
{
    public string $options = 'wp_options';

    public string $sitemeta = 'wp_sitemeta';

    /** Whether updates fail, like they do when the value isn't valid in the column's charset */
    public bool $refuseUpdates = false;

    /** Rows holding the option, like duplicates in sitemeta, which has no unique key */
    public int $rows = 1;

    /** Updates run, including those that changed nothing */
    public int $updates = 0;

    /**
     * @return string The query and its arguments, for get_var() and query()
     */
    public function prepare(string $query, mixed ...$args): string
    {
        return serialize([$query, $args]);
    }

    public function get_var(string $prepared): ?string
    {
        [$query, $args] = unserialize($prepared);
        $option = $args[0];

        if (! preg_match('/^SELECT (option|meta)_value FROM/', $query)) {
            throw new LogicException("Unexpected query: {$query}");
        }

        WordPress::$optionReads[] = $option;
        $value = array_key_exists($option, WordPress::$options) ? $this->stored($option) : null;

        if (WordPress::$onDatabaseRead !== null) {
            (WordPress::$onDatabaseRead)($option);
        }

        return $value;
    }

    /**
     * @return int|false Rows affected
     */
    public function query(string $prepared): int|false
    {
        [$query, $args] = unserialize($prepared);

        [$value, $option, $raw, $autoload] = match (true) {
            str_starts_with(
                $query,
                "UPDATE {$this->options} SET option_value = %s, autoload = %s WHERE option_name = %s AND option_value = %s",
            )
                => [
                $args[0],
                $args[2],
                $args[3],
                in_array($args[1], wp_autoload_values_to_autoload(), true),
            ],
            str_starts_with(
                $query,
                "UPDATE {$this->sitemeta} SET meta_value = %s WHERE meta_key = %s AND site_id = %d AND meta_value = %s",
            )
                => [
                $args[0],
                $args[1],
                $args[3],
                null,
            ],
            default => throw new LogicException("Unexpected query: {$query}"),
        };

        if (WordPress::$beforeDatabaseWrite !== null) {
            (WordPress::$beforeDatabaseWrite)($option);
        }

        $this->updates++;

        if ($this->refuseUpdates) {
            return false;
        }

        if (! array_key_exists($option, WordPress::$options) || $this->stored($option) !== $raw) {
            return 0;
        }

        WordPress::$options[$option] = maybe_unserialize($value);
        WordPress::$writes[] = $option;

        if ($autoload !== null) {
            WordPress::$autoload[$option] = $autoload;
        }

        return $this->rows;
    }

    private function stored(string $option): string
    {
        return (string) maybe_serialize(WordPress::$options[$option]);
    }
}
