<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The transaction date of a document: the day it really happened, typed on its form (today by default, never a
 * later day), next to created_at, which says when it was entered. The server's clock is UTC; a date is Jakarta's.
 */
class DocDate
{
    private const ZONE = 'Asia/Jakarta';

    public static function today(): string
    {
        return now(self::ZONE)->toDateString();
    }

    /** @return list<string> */
    public static function rule(): array
    {
        return ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.self::today()];
    }

    /** The column to save, empty while its migration has not run. */
    public static function column(string $table, string $column, ?string $date): array
    {
        return SchemaCache::hasColumn($table, $column) ? [$column => $date ?: self::today()] : [];
    }

    /** The date of a document; one from before the column has the day it was entered. */
    public static function of(Model $doc, string $column): ?string
    {
        return $doc->{$column} ? Carbon::parse($doc->{$column})->toDateString() : $doc->created_at?->copy()->timezone(self::ZONE)->toDateString();
    }

    /** The documents from / until a date. */
    public static function filter($query, string $table, string $column, string $operator, string $date): void
    {
        SchemaCache::hasColumn($table, $column) ? $query->whereDate($column, $operator, $date) : $query->whereDate('created_at', $operator, $date);
    }

    /** A moment on that date: now when it is today, else midday (only the day is known). */
    public static function moment(?string $date): Carbon
    {
        return ! $date || $date === self::today() ? now() : Carbon::parse("{$date} 12:00", self::ZONE)->utc();
    }
}
