<?php

namespace App\Services\Enrichment;

use Illuminate\Support\Str;

/**
 * Learns a company's personal email format from published examples (e.g. jane.doe@acme.com → first.last)
 * and builds candidate addresses for other contacts. Those are always classified "inferred" (PRD §6.3).
 */
class EmailPatternService
{
    /** Checked in order; the first that reproduces the local part wins. */
    public const PATTERNS = ['first.last', 'first_last', 'first-last', 'firstlast', 'f.last', 'flast', 'first.l', 'firstl', 'last.first', 'lastf', 'first', 'last'];

    /** Shared inboxes: never evidence of a personal pattern, and assigned to the company, not a person. */
    public const ROLE_INBOXES = '/^(info|contact|hello|hi|enquiries|enquiry|inquiries|inquiry|sales|office|admin|bookings?|reservations?|'
        .'events|careers|jobs|hr|support|help|team|mail|general|reception|accounts|billing|marketing|press|media|orders?|shop|'
        .'kontakt|bonjour|hola|ciao|reservas|reservierung|service|catering|feedback|privacy|gdpr|webmaster|post)([.\-_]?\d*)?$/i';

    public function isRoleInbox(string $email): bool
    {
        return (bool) preg_match(self::ROLE_INBOXES, Str::before(strtolower($email), '@'));
    }

    /** Which pattern produced this address for this person, if any. */
    public function patternFor(string $email, string $fullName): ?string
    {
        $local = Str::before(strtolower($email), '@');
        foreach (self::PATTERNS as $pattern) {
            $built = $this->build($pattern, $fullName);
            if ($built !== null && $built === $local) {
                return $pattern;
            }
        }

        return null;
    }

    /**
     * Most common pattern among [email, name] pairs on one domain. 'first' and 'last' only count when
     * nothing more specific matched, because "jane@" could be a one-off.
     *
     * @param  list<array{email: string, name: string}>  $examples
     * @return array{pattern: string, domain: string, examples: int}|null
     */
    public function learn(array $examples): ?array
    {
        $counts = [];
        foreach ($examples as $ex) {
            if ($this->isRoleInbox($ex['email']) || ! ($p = $this->patternFor($ex['email'], $ex['name']))) {
                continue;
            }
            $key = $p.'@'.Str::after(strtolower($ex['email']), '@');
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        if (! $counts) {
            return null;
        }
        uksort($counts, fn ($a, $b) => [$counts[$b], array_search(Str::before($a, '@'), self::PATTERNS)]
            <=> [$counts[$a], array_search(Str::before($b, '@'), self::PATTERNS)]);
        $key = array_key_first($counts);

        return ['pattern' => Str::before($key, '@'), 'domain' => Str::after($key, '@'), 'examples' => $counts[$key]];
    }

    /** Local part for a person, or null when the name lacks a part the pattern needs. */
    public function build(string $pattern, string $fullName): ?string
    {
        $parts = array_values(array_filter(preg_split('/\s+/', strtolower(Str::ascii($fullName))), fn ($p) => $p !== ''));
        $parts = array_map(fn ($p) => preg_replace('/[^a-z]/', '', $p), $parts);
        $parts = array_values(array_filter($parts));
        if (count($parts) < 1) {
            return null;
        }
        $first = $parts[0];
        $last = count($parts) > 1 ? end($parts) : null;
        $needsLast = ! in_array($pattern, ['first'], true);
        if ($needsLast && ! $last) {
            return null;
        }

        return match ($pattern) {
            'first.last' => "{$first}.{$last}",
            'first_last' => "{$first}_{$last}",
            'first-last' => "{$first}-{$last}",
            'firstlast' => $first.$last,
            'f.last' => $first[0].'.'.$last,
            'flast' => $first[0].$last,
            'first.l' => $first.'.'.$last[0],
            'firstl' => $first.$last[0],
            'last.first' => "{$last}.{$first}",
            'lastf' => $last.$first[0],
            'first' => $first,
            'last' => $last,
            default => null,
        };
    }
}
