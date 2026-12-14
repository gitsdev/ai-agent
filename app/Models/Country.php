<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Country extends Model
{
    protected $primaryKey = 'code';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['code', 'name', 'region', 'timezone', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function complianceRule(): HasOne
    {
        return $this->hasOne(CountryComplianceRule::class, 'country_code', 'code');
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('is_active', true)->orderBy('name');
    }

    /** @return array<string,string> code => name */
    public static function options(): array
    {
        return static::active()->pluck('name', 'code')->all();
    }

    /** Resolve an ISO code or a country name (case-insensitive). */
    public static function resolve(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $aliases = ['UK' => 'GB', 'UNITED KINGDOM' => 'GB', 'USA' => 'US', 'UNITED STATES OF AMERICA' => 'US', 'UAE' => 'AE'];
        $upper = strtoupper($value);
        if (isset($aliases[$upper])) {
            return $aliases[$upper];
        }
        if (strlen($value) === 2) {
            return static::whereKey($upper)->value('code');
        }

        return static::whereRaw('LOWER(name) = ?', [strtolower($value)])->value('code');
    }
}
