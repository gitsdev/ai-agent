<?php

namespace App\Enums;

/** PRD §6.3. An inferred email must never be presented as verified. */
enum EmailClassification: string
{
    use HasOptions;

    case Published = 'published';  // found directly on an authorized public source
    case Inferred = 'inferred';    // generated from a company pattern; not confirmed
    case Verified = 'verified';    // checked through a permitted verification process
    case Unknown = 'unknown';      // no reliable email found

    public function color(): string
    {
        return match ($this) {
            self::Published => 'blue',
            self::Inferred => 'amber',
            self::Verified => 'green',
            self::Unknown => 'gray',
        };
    }

    /** Classifications a user may assign directly (verified only via EmailVerificationService). */
    public static function manuallyAssignable(): array
    {
        return [self::Published->value, self::Inferred->value, self::Unknown->value];
    }
}
