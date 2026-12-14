<?php

namespace App\Enums;

/** Contact identification priority (PRD §6.1). Lower priority number = contacted first. */
enum ContactRole: string
{
    use HasOptions;

    case Owner = 'owner';
    case Founder = 'founder';
    case Executive = 'executive';
    case Management = 'management';
    case Operations = 'operations';
    case Technology = 'technology';
    case Digital = 'digital';
    case Other = 'other';

    public function priority(): int
    {
        return (int) config('guild.contact_priority.'.$this->value, 99);
    }

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Business owner',
            self::Founder => 'Founder',
            self::Executive => 'Executive leadership (CEO, MD, President)',
            self::Management => 'Business management (GM, Director)',
            self::Operations => 'Operations',
            self::Technology => 'Technology (CTO, IT Director)',
            self::Digital => 'Digital & e-commerce',
            self::Other => 'Other',
        };
    }

    /** Best-effort mapping from a job title; AI refines ambiguous cases later (Phase 3/4). */
    public static function fromTitle(?string $title): self
    {
        $t = ' '.strtolower((string) $title).' ';

        return match (true) {
            (bool) preg_match('/\b(owner|proprietor|co-owner|co owner)\b/', $t) => self::Owner,
            (bool) preg_match('/\b(founder|co-founder|cofounder)\b/', $t) => self::Founder,
            (bool) preg_match('/\b(ceo|chief executive|president|managing director|\bmd\b|managing partner)\b/', $t) => self::Executive,
            (bool) preg_match('/\b(cto|cio|chief technology|chief information|it director|head of it|technology (head|director)|it manager)\b/', $t) => self::Technology,
            (bool) preg_match('/\b(e-?commerce|digital transformation|head of digital|digital director|online)\b/', $t) => self::Digital,
            (bool) preg_match('/\b(operations|coo|chief operating)\b/', $t) => self::Operations,
            (bool) preg_match('/\b(general manager|business director|director|partner|manager)\b/', $t) => self::Management,
            default => self::Other,
        };
    }
}
