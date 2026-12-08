<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One operator setting: a key/value row.
 *
 * `value` is encrypted at rest for every row — keys and model ids share
 * one code path — and is never rendered back to a page. A null or blank
 * value deletes the row: there is no distinction between "empty" and
 * "absent" here.
 *
 * Note: `->value()` on the query builder would return the raw encrypted
 * string (no cast), so `get()` hydrates the row and reads the attribute
 * to let the `encrypted` cast decrypt it.
 */
class Setting extends Model
{
    protected $fillable = ['key', 'value'];

    protected $casts = [
        'value' => 'encrypted',
    ];

    public static function get(string $key): ?string
    {
        return static::query()->where('key', $key)->first()?->value;
    }

    public static function set(string $key, ?string $value): void
    {
        if ($value === null || trim($value) === '') {
            static::query()->where('key', $key)->delete();

            return;
        }

        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
