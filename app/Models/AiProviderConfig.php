<?php

namespace App\Models;

use App\Enums\AiProvider;
use Illuminate\Database\Eloquent\Model;

class AiProviderConfig extends Model
{
    protected $fillable = ['provider', 'model', 'input_price_per_mtok', 'output_price_per_mtok', 'is_enabled', 'requests_per_minute', 'prices_reviewed_at'];

    protected $casts = [
        'provider' => AiProvider::class,
        'input_price_per_mtok' => 'float',
        'output_price_per_mtok' => 'float',
        'is_enabled' => 'boolean',
        'prices_reviewed_at' => 'datetime',
    ];

    public static function for(AiProvider $provider): self
    {
        return static::firstOrCreate(['provider' => $provider->value], self::defaultsFor($provider));
    }

    /** Initial values from config/guild.php (prices are list prices to be reviewed by an admin). */
    public static function defaultsFor(AiProvider $provider): array
    {
        $c = config('guild.ai.'.$provider->value);

        return [
            'model' => $c['model'],
            'input_price_per_mtok' => $c['input_price_per_mtok'],
            'output_price_per_mtok' => $c['output_price_per_mtok'],
            'is_enabled' => true,
            'requests_per_minute' => $c['requests_per_minute'] ?? null,
            'prices_reviewed_at' => null,
        ];
    }

    /** USD for a token count at this model's prices. */
    public function cost(int $inputTokens, int $outputTokens): float
    {
        return ($inputTokens * $this->input_price_per_mtok + $outputTokens * $this->output_price_per_mtok) / 1_000_000;
    }

    public function pricesStale(): bool
    {
        return ! $this->prices_reviewed_at || $this->prices_reviewed_at->lt(now()->subDays(90));
    }
}
