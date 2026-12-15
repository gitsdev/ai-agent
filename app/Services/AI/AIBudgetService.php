<?php

namespace App\Services\AI;

use App\Enums\AiProvider;
use App\Models\AiBudgetReservation;
use App\Models\AiDailyBudget;
use App\Services\Audit\ActivityLogger;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Claude daily spending ceiling (PRD §9.4–9.6, §16.3).
 *
 * Every Claude request first reserves its worst-case cost inside a transaction that locks the day's
 * budget row (SELECT … FOR UPDATE), so concurrent workers can never spend the same remaining balance.
 * After the call the reservation is committed at the actual cost, or released if the request certainly
 * never reached Anthropic. Reservations that are never settled expire and count as spent at the estimate.
 * Amounts are handled as integer micro-dollars to avoid floating-point drift.
 */
class AIBudgetService
{
    public function __construct(private readonly ActivityLogger $audit) {}

    public static function today(): string
    {
        return now('UTC')->toDateString();
    }

    /** Start of the next UTC budget day (when exhausted Claude work becomes eligible again). */
    public function nextReset(): \Illuminate\Support\Carbon
    {
        return now('UTC')->addDay()->startOfDay()->setTimezone(config('app.timezone'));
    }

    public function dailyLimit(): float
    {
        return (float) Settings::get('ai.claude.daily_budget_usd');
    }

    /** The day's row, created on first use with the current limit. */
    public function row(?string $date = null, AiProvider $provider = AiProvider::Claude): AiDailyBudget
    {
        $date ??= self::today();
        DB::table('ai_daily_budgets')->insertOrIgnore([
            'provider' => $provider->value, 'budget_date' => $date, 'limit_usd' => $this->dailyLimit(),
            'reserved_usd' => 0, 'spent_usd' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return AiDailyBudget::where('provider', $provider->value)->whereDate('budget_date', $date)->firstOrFail();
    }

    /** Reserve the estimate, or return null when it does not fit in what is left today. */
    public function reserve(string $taskType, string $model, float $estimateUsd): ?AiBudgetReservation
    {
        $estimate = self::micro($estimateUsd);
        if ($estimate <= 0) {
            throw new \InvalidArgumentException('A reservation needs a positive estimate.');
        }
        $date = self::today();
        $this->row($date);   // make sure the row exists before locking it

        $reservation = DB::transaction(function () use ($taskType, $model, $estimate, $date) {
            $row = AiDailyBudget::where('provider', AiProvider::Claude->value)->whereDate('budget_date', $date)->lockForUpdate()->firstOrFail();
            $available = self::micro($row->limit_usd) - self::micro($row->spent_usd) - self::micro($row->reserved_usd);
            if ($estimate > $available) {
                return null;
            }
            $row->reserved_usd = self::usd(self::micro($row->reserved_usd) + $estimate);
            $row->save();

            return AiBudgetReservation::create([
                'provider' => AiProvider::Claude->value, 'budget_date' => $date, 'task_type' => $taskType, 'model' => $model,
                'estimated_usd' => self::usd($estimate), 'status' => AiBudgetReservation::RESERVED,
                'expires_at' => now()->addMinutes((int) config('guild.ai.claude.reservation_ttl_minutes')),
            ]);
        });

        $this->audit->log($reservation ? 'ai.budget.reserved' : 'ai.budget.rejected', $reservation, [
            'task_type' => $taskType, 'estimate_usd' => self::usd($estimate), 'model' => $model,
        ]);

        return $reservation;
    }

    /** Settle at the actual cost; the unused part of the estimate returns to the day's balance. */
    public function commit(AiBudgetReservation $reservation, float $actualUsd): void
    {
        $this->settle($reservation, AiBudgetReservation::COMMITTED, self::micro($actualUsd), 'ai.budget.committed');
    }

    /** The request certainly never reached Anthropic: return the whole reservation. */
    public function release(AiBudgetReservation $reservation): void
    {
        $this->settle($reservation, AiBudgetReservation::RELEASED, 0, 'ai.budget.released');
    }

    /** Recovery: reservations never settled may have been billed, so they count as spent at the estimate. */
    public function expireStale(): int
    {
        $n = 0;
        foreach (AiBudgetReservation::where('status', AiBudgetReservation::RESERVED)->where('expires_at', '<', now())->get() as $r) {
            $n += $this->settle($r, AiBudgetReservation::EXPIRED, self::micro($r->estimated_usd), 'ai.budget.expired') ? 1 : 0;
        }

        return $n;
    }

    private function settle(AiBudgetReservation $reservation, string $status, int $spent, string $event): bool
    {
        $done = DB::transaction(function () use ($reservation, $status, $spent) {
            // Lock order: budget row, then reservation (same as reserve()).
            $row = AiDailyBudget::where('provider', $reservation->provider)
                ->whereDate('budget_date', $reservation->budget_date->toDateString())->lockForUpdate()->firstOrFail();
            $r = AiBudgetReservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            if ($r->status !== AiBudgetReservation::RESERVED) {
                return false;   // already settled (e.g. expired by recovery while the call was slow)
            }
            $row->reserved_usd = self::usd(max(0, self::micro($row->reserved_usd) - self::micro($r->estimated_usd)));
            $row->spent_usd = self::usd(self::micro($row->spent_usd) + $spent);
            $row->save();
            $r->update(['status' => $status, 'actual_usd' => self::usd($spent), 'settled_at' => now()]);

            return true;
        });

        if ($done) {
            $reservation->refresh();
            $this->audit->log($event, $reservation, ['estimate_usd' => $reservation->estimated_usd, 'actual_usd' => $reservation->actual_usd]);
        }

        return $done;
    }

    /** Admin change of the daily limit (applies to today's row and future days). Audited. */
    public function setDailyLimit(float $usd, ?int $userId): void
    {
        $old = $this->dailyLimit();
        Settings::set('ai.claude.daily_budget_usd', round($usd, 6), $userId);
        \Illuminate\Support\Facades\Cache::forget(\App\Models\Setting::CACHE_KEY);
        $this->row()->update(['limit_usd' => round($usd, 6)]);
        $this->audit->log('ai.budget.limit_changed', null, ['from' => $old, 'to' => round($usd, 6)], $userId);
    }

    /** @return array{limit: float, spent: float, reserved: float, remaining: float, status: string} */
    public function status(): array
    {
        $row = $this->row();
        $used = $row->spent_usd + $row->reserved_usd;
        $status = match (true) {
            $row->remaining() <= 0.000001 => 'exhausted',
            $row->limit_usd > 0 && $used / $row->limit_usd >= (float) config('guild.ai.claude.near_limit_ratio') => 'near_limit',
            default => 'available',
        };

        return ['limit' => $row->limit_usd, 'spent' => $row->spent_usd, 'reserved' => $row->reserved_usd, 'remaining' => $row->remaining(), 'status' => $status];
    }

    public static function micro(float|string|null $usd): int
    {
        return (int) round(((float) $usd) * 1_000_000);
    }

    public static function usd(int $micro): float
    {
        return round($micro / 1_000_000, 6);
    }
}
