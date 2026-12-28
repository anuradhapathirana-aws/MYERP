<?php

declare(strict_types=1);

namespace App\Support;

/**
 * LIKE patterns from user input. Queries are already parameterised (no SQL
 * injection); this stops % and _ in a search box acting as wildcards, which
 * turns a lookup into a full-table scan or matches far more than asked.
 */
final class Like
{
    public static function escape(string|int|float|null $value): string
    {
        return addcslashes((string) $value, '%_\\');
    }

    /** '%value%' with the value's own wildcards escaped. */
    public static function contains(string|int|float|null $value): string
    {
        return '%' . self::escape($value) . '%';
    }

    /** 'value%' with the value's own wildcards escaped. */
    public static function startsWith(string|int|float|null $value): string
    {
        return self::escape($value) . '%';
    }
}
