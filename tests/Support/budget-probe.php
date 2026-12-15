<?php

// Child process for the budget concurrency test: waits for a shared start time, then tries one reservation.
// Usage: php budget-probe.php <start-unix-float> <estimate-usd>
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[$_, $start, $estimate] = $argv;
while (microtime(true) < (float) $start) {
    usleep(1000);
}
$r = app(App\Services\AI\AIBudgetService::class)->reserve('lead_scoring', 'claude-test', (float) $estimate);
echo $r ? 'OK' : 'REJECTED';
