<?php

namespace App\Models;

use App\Enums\PermissionStatus;
use App\Enums\RobotsStatus;
use App\Enums\SourceType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Source Registry entry (PRD §11). */
class DataSource extends Model
{
    protected $fillable = [
        'name', 'domain', 'type', 'country_code', 'adapter', 'terms_url', 'permission_status', 'robots_status',
        'crawl_delay_seconds', 'max_pages_per_day', 'config', 'review_notes', 'last_reviewed_at', 'reviewed_by',
        'is_enabled', 'is_system',
    ];

    protected $casts = [
        'type' => SourceType::class,
        'permission_status' => PermissionStatus::class,
        'robots_status' => RobotsStatus::class,
        'config' => 'array',
        'last_reviewed_at' => 'datetime',
        'is_enabled' => 'boolean',
        'is_system' => 'boolean',
    ];

    public const CSV_IMPORT = 'CSV import';

    public const MANUAL_ENTRY = 'Manual entry';

    public const USER_URLS = 'User-provided URLs';

    public const COMPANY_WEBSITES = 'Company websites';

    /** Only these may be used by automated discovery workers. */
    public function scopeUsable(Builder $q): Builder
    {
        return $q->where('permission_status', PermissionStatus::Approved->value)->where('is_enabled', true);
    }

    public function isUsable(): bool
    {
        return $this->permission_status === PermissionStatus::Approved && $this->is_enabled;
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country_code', 'code');
    }

    public static function system(string $name): self
    {
        return static::where('name', $name)->where('is_system', true)->firstOrFail();
    }
}
