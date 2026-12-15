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

    /**
     * Best-effort mapping from a job title, in English and common European languages
     * (e.g. German "Inhaber", "Geschäftsführer" from an Impressum page). AI refines unclear titles in Phase 4.
     */
    public static function fromTitle(?string $title): self
    {
        $t = ' '.mb_strtolower((string) $title).' ';
        $is = fn (string $words) => (bool) preg_match('/(?<![\p{L}])('.$words.')(?![\p{L}])/u', $t);

        return match (true) {
            $is('owner|proprietor|co-owner|co owner|inhaber|inhaberin|eigentümer|propriétaire|propietari[oa]|dueñ[oa]|titolare|proprietari[oa]|eigenaar|dono|dona') => self::Owner,
            $is('founder|co-founder|cofounder|gründer|gründerin|mitgründer|fondat(eur|rice)|cofondat(eur|rice)|fundador|fundadora|fondat(ore|rice)|oprichter|medeoprichter') => self::Founder,
            $is('ceo|chief executive|president|managing director|md|managing partner|geschäftsführer|geschäftsführerin|pdg|président|directeur général|directrice générale|gérant|gérante|director general|directora general|amministratore delegato|direttore generale|algemeen directeur|directeur-eigenaar') => self::Executive,
            $is('cto|cio|chief technology|chief information|it director|head of it|technology (head|director)|it manager|it-leiter|directeur informatique|responsable informatique|director de tecnología|responsabile it') => self::Technology,
            $is('e-?commerce|digital transformation|head of digital|digital director|online manager|digital manager|marketing digital') => self::Digital,
            $is('operations|coo|chief operating|betriebsleiter|betriebsleiterin|directeur des opérations|director de operaciones|responsabile operativo') => self::Operations,
            $is('general manager|business director|director|partner|manager|leiter|leiterin|directeur|directrice|gerente|direttore|direttrice|bedrijfsleider') => self::Management,
            default => self::Other,
        };
    }
}