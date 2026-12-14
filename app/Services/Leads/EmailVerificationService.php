<?php

namespace App\Services\Leads;

use App\Enums\EmailClassification;
use App\Models\ContactEmail;
use App\Services\Audit\ActivityLogger;

/**
 * The only path by which an email becomes "verified" (PRD §6.3).
 * The method must name a permitted verification process (e.g. "manual_confirmation").
 */
class EmailVerificationService
{
    private static ?int $verifyingId = null;

    public const METHODS = ['manual_confirmation', 'recipient_reply'];

    public function __construct(private readonly ActivityLogger $audit) {}

    public function markVerified(ContactEmail $email, string $method, ?int $userId = null): ContactEmail
    {
        if (! in_array($method, self::METHODS, true)) {
            throw new \InvalidArgumentException("Unknown verification method [{$method}].");
        }

        self::$verifyingId = $email->id;
        try {
            $email->classification = EmailClassification::Verified;
            $email->verified_at = now();
            $email->verified_by_method = $method;
            $email->save();
        } finally {
            self::$verifyingId = null;
        }

        $this->audit->log('email.verified', $email, ['method' => $method], $userId);

        return $email;
    }

    public static function isVerifying(ContactEmail $email): bool
    {
        return self::$verifyingId !== null && self::$verifyingId === $email->id;
    }
}
