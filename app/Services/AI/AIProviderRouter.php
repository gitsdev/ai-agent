<?php

namespace App\Services\AI;

use App\Enums\AiProvider;
use App\Models\AiProviderConfig;
use App\Models\AiTaskSetting;
use App\Models\AiUsageLog;
use App\Services\AI\Providers\AiClient;
use App\Services\AI\Providers\ClaudeClient;
use App\Services\AI\Providers\GeminiClient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Every AI request goes through here (PRD §9.3, PLAN §6.2):
 *  1. read the task's routing settings and decide whether Claude is warranted (preference, lead-score
 *     threshold, or an explicit user request);
 *  2. for Claude, reserve the worst-case cost in the daily budget; if it does not fit, use Gemini when the
 *     task allows it (PRD §9.5), otherwise report "awaiting budget";
 *  3. call the provider, settle the reservation at the actual cost, log tokens/cost/latency;
 *  4. validate the JSON against the task schema; Claude refusals or bad output fall back to Gemini,
 *     bad Gemini output is retried once and then sent for review.
 */
class AIProviderRouter
{
    public function __construct(
        private readonly AIBudgetService $budget,
        private readonly SchemaValidator $validator,
        private readonly ClaudeClient $claude,
        private readonly GeminiClient $gemini,
    ) {}

    public function client(AiProvider $provider): AiClient
    {
        return $provider === AiProvider::Claude ? $this->claude : $this->gemini;
    }

    public function anyAvailable(): bool
    {
        return $this->gemini->available() || $this->claude->available();
    }

    /**
     * @param  array{score?: int|null, force_claude?: bool}  $options
     *
     * @throws AwaitingBudgetException  Claude is required, the budget is exhausted and Gemini may not be used
     * @throws AiUnavailableException   no provider can complete the task (needs review)
     * @throws AiProviderException      a temporary provider failure (retry later)
     */
    public function run(AiRequest $request, ?Model $subject = null, array $options = []): AiResult
    {
        $settings = AiTaskSetting::for($request->taskType);
        $request = $request->withMaxTokens($settings->max_tokens, $settings->effort);

        $wantsClaude = $settings->preferred_provider === AiProvider::Claude
            || ($settings->allow_claude && (($options['force_claude'] ?? false)
                || ($settings->escalate_at_score !== null && ($options['score'] ?? -1) >= $settings->escalate_at_score)));

        $fallbackReason = null;
        if ($wantsClaude && $this->claude->available()) {
            $result = $this->viaClaude($request, $subject, $fallbackReason);
            if ($result) {
                return $result;
            }
            if (! $settings->allow_gemini_fallback) {
                throw $fallbackReason === 'budget'
                    ? new AwaitingBudgetException('The Claude daily budget cannot cover this request; it will run after the UTC reset.')
                    : new AiUnavailableException("Claude could not complete the task ({$fallbackReason}) and Gemini fallback is off.");
            }
        } elseif ($wantsClaude) {
            $fallbackReason = 'claude_unavailable';
        }

        return $this->viaGemini($request, $subject, $fallbackReason);
    }

    /** Returns null when the caller should fall back; $fallbackReason says why. */
    private function viaClaude(AiRequest $request, ?Model $subject, ?string &$fallbackReason): ?AiResult
    {
        $cfg = AiProviderConfig::for(AiProvider::Claude);
        $estimate = $this->estimate($cfg, $this->claude->countInputTokens($request, $cfg->model), $request->maxTokens);

        $reservation = $this->budget->reserve($request->taskType->value, $cfg->model, $estimate);
        if (! $reservation) {
            $this->log(AiProvider::Claude, $cfg->model, $request, $subject, 'budget_rejected', estimated: $estimate);
            $fallbackReason = 'budget';

            return null;
        }

        $started = microtime(true);
        try {
            $response = $this->claude->send($request, $cfg->model);
        } catch (AiProviderException $e) {
            $e->mayHaveBeenBilled ? $this->budget->commit($reservation, $estimate) : $this->budget->release($reservation);
            $this->log(AiProvider::Claude, $cfg->model, $request, $subject, 'error', estimated: $estimate, error: $e->getMessage(),
                latency: $started, reservationId: $reservation->id, cost: $e->mayHaveBeenBilled ? $estimate : 0);
            $fallbackReason = 'claude_error';

            return null;
        }

        $cost = $cfg->cost($response->inputTokens, $response->outputTokens);
        $this->budget->commit($reservation, $cost);

        $problems = $this->problems($request, $response);
        $status = $response->refused ? 'refused' : ($problems ? 'invalid_output' : 'success');
        $log = $this->log(AiProvider::Claude, $cfg->model, $request, $subject, $status, $response, $estimate,
            error: $problems ? Str::limit(implode('; ', $problems), 480) : null, latency: $started, reservationId: $reservation->id, cost: $cost);

        if ($status !== 'success') {
            $fallbackReason = $response->refused ? 'claude_refused' : 'invalid_output';

            return null;
        }

        return new AiResult($response->data, AiProvider::Claude, $cfg->model, $log, $request->promptVersion);
    }

    private function viaGemini(AiRequest $request, ?Model $subject, ?string $fallbackReason): AiResult
    {
        if (! $this->gemini->available()) {
            if ($fallbackReason === 'budget') {
                throw new AwaitingBudgetException('The Claude daily budget cannot cover this request and Gemini is not configured; it will run after the UTC reset.');
            }
            throw new AiUnavailableException('Gemini is not configured (API key, model or enabled flag)'.($fallbackReason ? " and Claude was not usable ({$fallbackReason})" : '').'.');
        }
        $cfg = AiProviderConfig::for(AiProvider::Gemini);

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $started = microtime(true);
            try {
                $response = $this->gemini->send($request, $cfg->model);
            } catch (AiProviderException $e) {
                $this->log(AiProvider::Gemini, $cfg->model, $request, $subject, 'error', error: $e->getMessage(), latency: $started, fallbackReason: $fallbackReason);
                throw $e;
            }
            $cost = $cfg->cost($response->inputTokens, $response->outputTokens);
            $problems = $this->problems($request, $response);
            $status = $response->refused ? 'refused' : ($problems ? 'invalid_output' : 'success');
            $log = $this->log(AiProvider::Gemini, $cfg->model, $request, $subject, $status, $response,
                error: $problems ? Str::limit(implode('; ', $problems), 480) : null, latency: $started, fallbackReason: $fallbackReason, cost: $cost);

            if ($status === 'success') {
                return new AiResult($response->data, AiProvider::Gemini, $cfg->model, $log, $request->promptVersion, $fallbackReason);
            }
            if ($response->refused) {
                break;
            }
        }

        throw new AiUnavailableException('The AI output could not be used ('.($response->refused ? 'declined by the provider' : 'did not match the expected format').').');
    }

    /** Upper bound: input × in-price + max_tokens × out-price, plus the safety margin (PLAN §6.3). */
    public function estimate(AiProviderConfig $cfg, int $inputTokens, int $maxTokens): float
    {
        $margin = (float) config('guild.ai.claude.safety_margin');

        return round($cfg->cost($inputTokens, $maxTokens) * (1 + $margin), 6);
    }

    /** @return list<string> */
    private function problems(AiRequest $request, AiResponse $response): array
    {
        if ($response->refused) {
            return ['refused'];
        }
        if ($response->truncated) {
            return ['output cut off at max_tokens'];
        }
        if ($response->data === null) {
            return ['not valid JSON'];
        }

        return $this->validator->validate($response->data, $request->schema);
    }

    private function log(
        AiProvider $provider, string $model, AiRequest $request, ?Model $subject, string $status, ?AiResponse $response = null,
        ?float $estimated = null, ?string $error = null, ?float $latency = null, ?int $reservationId = null,
        ?string $fallbackReason = null, float $cost = 0,
    ): AiUsageLog {
        return AiUsageLog::create([
            'provider' => $provider->value,
            'model' => $model,
            'task_type' => $request->taskType->value,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'input_tokens' => $response?->inputTokens ?? 0,
            'output_tokens' => $response?->outputTokens ?? 0,
            'cost_usd' => round($cost, 6),
            'estimated_usd' => $estimated,
            'latency_ms' => $latency ? (int) round((microtime(true) - $latency) * 1000) : null,
            'status' => $status,
            'fallback_reason' => $fallbackReason,
            'error' => $error ? Str::limit($error, 490) : null,
            'prompt_version' => $request->promptVersion,
            'reservation_id' => $reservationId,
        ]);
    }
}
