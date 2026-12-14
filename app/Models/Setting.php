<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Key/value application settings, editable from the admin UI.
 * Use App\Support\Settings to read values (falls back to config/guild.php defaults).
 */
class Setting extends Model
{
    protected $fillable = ['key', 'value', 'group', 'description', 'updated_by'];

    protected $casts = [
        'value' => 'json',
    ];

    public const CACHE_KEY = 'guild.settings.all';

    protected static function booted(): void
    {
        $flush = fn () => Cache::forget(self::CACHE_KEY);
        static::saved($flush);
        static::deleted($flush);
    }
}
