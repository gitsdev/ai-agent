<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Reads tunable settings: database value first, then config('guild.*') default.
 */
class Settings
{
    public static function get(string $key, mixed $default = null): mixed
    {
        $all = self::all();

        if (array_key_exists($key, $all)) {
            return $all[$key];
        }

        return config('guild.'.$key, $default);
    }

    public static function set(string $key, mixed $value, ?int $userId = null, string $group = 'general'): Setting
    {
        return Setting::updateOrCreate(
            ['key' => $key],
            ['value' => $value, 'updated_by' => $userId, 'group' => Arr::first(explode('.', $key)) ?: $group],
        );
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        return Cache::remember(Setting::CACHE_KEY, 300, function () {
            if (! Schema::hasTable('settings')) {
                return [];
            }

            return Setting::query()->pluck('value', 'key')->all();
        });
    }
}
