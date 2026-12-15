<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CompanyInsight extends Model
{
    protected $fillable = ['company_id', 'task_type', 'payload', 'provider', 'model', 'prompt_version', 'ai_usage_log_id'];

    protected $casts = ['payload' => 'array'];
}
