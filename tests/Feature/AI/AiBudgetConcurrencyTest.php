<?php

namespace Tests\Feature\AI;

use App\Models\AiBudgetReservation;
use App\Services\AI\AIBudgetService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

/**
 * PRD §16.3: concurrent Claude requests must never exceed the daily limit.
 * Runs 20 real PHP processes that all try to reserve at the same moment against the test database
 * (no transaction wrapper, so the processes see each other's committed rows and row locks).
 */
class AiBudgetConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_twenty_parallel_reservations_never_exceed_the_daily_limit(): void
    {
        config(['guild.ai.claude.daily_budget_usd' => 0.10]);
        app(AIBudgetService::class)->row()->update(['limit_usd' => 0.10]);

        $php = PHP_BINARY;
        $probe = base_path('tests/Support/budget-probe.php');
        $start = microtime(true) + 3.0;   // all processes boot first, then start together
        $env = array_merge(getenv(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => config('database.connections.mysql.database'),
            'CACHE_STORE' => 'array',
            'DB_URL' => '',
        ]);

        $procs = [];
        for ($i = 0; $i < 20; $i++) {
            $pipes = [];
            $procs[] = [proc_open([$php, $probe, sprintf('%.6F', $start), '0.006'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env), $pipes];
        }
        $outputs = [];
        foreach ($procs as [$proc, $pipes]) {
            $outputs[] = trim(stream_get_contents($pipes[1])).trim(stream_get_contents($pipes[2]));
            proc_close($proc);
        }

        $ok = count(array_filter($outputs, fn ($o) => $o === 'OK'));
        $rejected = count(array_filter($outputs, fn ($o) => $o === 'REJECTED'));
        $this->assertSame(20, $ok + $rejected, 'unexpected output: '.implode(' | ', array_unique($outputs)));

        // 16 × $0.006 = $0.096 fits; a 17th would be $0.102.
        $this->assertSame(16, $ok);
        $this->assertSame(16, AiBudgetReservation::count());
        $row = app(AIBudgetService::class)->row();
        $this->assertEqualsWithDelta(0.096, $row->reserved_usd, 1e-9);
        $this->assertLessThanOrEqual($row->limit_usd, $row->reserved_usd + $row->spent_usd);
    }
}
