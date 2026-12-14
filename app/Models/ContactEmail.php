<?php

namespace App\Models;

use App\Enums\EmailClassification;
use App\Services\Leads\EmailVerificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ContactEmail extends Model
{
    protected $fillable = [
        'company_id', 'contact_id', 'email', 'classification', 'mx_valid', 'pattern_used', 'source_url',
    ];

    protected $casts = [
        'classification' => EmailClassification::class,
        'mx_valid' => 'boolean',
        'verified_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (ContactEmail $e) {
            $e->email = strtolower(trim($e->email));

            // PRD §6.3: an email may only become "verified" through the permitted verification process.
            if ($e->classification === EmailClassification::Verified
                && $e->isDirty('classification')
                && ! EmailVerificationService::isVerifying($e)) {
                throw new LogicException('Emails can only be marked verified through EmailVerificationService.');
            }
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
