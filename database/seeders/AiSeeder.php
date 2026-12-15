<?php

namespace Database\Seeders;

use App\Enums\AiProvider;
use App\Enums\AiTaskType;
use App\Models\AiProviderConfig;
use App\Models\AiTaskSetting;
use Illuminate\Database\Seeder;

/** AI provider settings and per-task routing defaults (PLAN §6). Idempotent: existing rows are kept. */
class AiSeeder extends Seeder
{
    public function run(): void
    {
        foreach (AiProvider::cases() as $provider) {
            AiProviderConfig::for($provider);
        }
        foreach (AiTaskType::cases() as $type) {
            AiTaskSetting::for($type);
        }
    }
}
