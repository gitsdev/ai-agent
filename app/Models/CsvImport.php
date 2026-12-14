<?php

namespace App\Models;

use App\Enums\EmailClassification;
use App\Enums\ImportStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CsvImport extends Model
{
    protected $fillable = [
        'user_id', 'lead_list_id', 'data_source_id', 'original_filename', 'stored_path', 'headers', 'mapping',
        'default_country_code', 'email_classification', 'source_note', 'status', 'total_rows', 'processed_rows',
        'companies_created', 'companies_matched', 'contacts_created', 'failed_rows', 'errors', 'locked_until',
        'completed_at',
    ];

    protected $casts = [
        'headers' => 'array',
        'mapping' => 'array',
        'errors' => 'array',
        'status' => ImportStatus::class,
        'email_classification' => EmailClassification::class,
        'locked_until' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function leadList(): BelongsTo
    {
        return $this->belongsTo(LeadList::class);
    }

    public function progressPercent(): int
    {
        return $this->total_rows > 0 ? (int) floor($this->processed_rows * 100 / $this->total_rows) : 0;
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [ImportStatus::Completed, ImportStatus::Failed], true);
    }
}
