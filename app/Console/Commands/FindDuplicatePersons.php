<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Webkul\Contact\Models\Person;

/**
 * Scans every Person for an email or phone shared with another Person —
 * the same situation found manually for Fabián López (persons.id 1413/1414).
 * Read-only: reports pairs to review, does not touch data.
 *
 * Splits results into two buckets instead of one flat list, because not
 * every shared email/phone is a duplicate contact: a few in this CRM's data
 * are legitimate shared company mailboxes/phones used by different real
 * people (e.g. an "administracion@..." or "sarlaft@..." inbox) — merging
 * those would wrongly combine two different people's Lead history.
 *
 *   - ALTA CONFIANZA: same name (ignoring case/accents/spacing), or one side
 *     is a placeholder name (empty, "Sin nombre", or just the phone number
 *     itself — the signature of a contact auto-created with no real data).
 *     Prints a ready-to-run `crm:merge-persons` line for each.
 *   - REVISAR A MANO: names genuinely differ. Could still be the same person
 *     under two spellings, or two different people sharing a mailbox/phone —
 *     needs a human to check before merging.
 */
class FindDuplicatePersons extends Command
{
    protected $signature = 'crm:find-duplicate-persons';

    protected $description = 'List every email/phone shared by more than one Person, split into safe-to-merge vs needs-review (read-only)';

    public function handle(): int
    {
        $people = Person::withCount('leads')->get(['id', 'name', 'emails', 'contact_numbers']);

        $this->reportDuplicates($people, 'emails', 'Correos');
        $this->reportDuplicates($people, 'contact_numbers', 'Teléfonos');

        return self::SUCCESS;
    }

    protected function reportDuplicates($people, string $column, string $title): void
    {
        $byValue = [];

        foreach ($people as $person) {
            foreach ($person->{$column} ?? [] as $entry) {
                $value = trim((string) ($entry['value'] ?? ''));

                if ($value === '') {
                    continue;
                }

                $byValue[$value][] = $person;
            }
        }

        $duplicates = array_filter($byValue, fn ($persons) => count($persons) > 1);

        $highConfidence = [];
        $needsReview = [];

        foreach ($duplicates as $value => $persons) {
            if ($this->looksLikeSamePerson($value, $persons)) {
                $highConfidence[$value] = $persons;
            } else {
                $needsReview[$value] = $persons;
            }
        }

        $this->info("{$title} duplicados: ".count($duplicates)." (alta confianza: ".count($highConfidence).", revisar a mano: ".count($needsReview).")");

        if ($highConfidence) {
            $this->newLine();
            $this->line("  --- ALTA CONFIANZA (mismo nombre, o un lado sin nombre real) ---");

            foreach ($highConfidence as $value => $persons) {
                $this->printGroup($value, $persons, true);
            }
        }

        if ($needsReview) {
            $this->newLine();
            $this->line('  --- REVISAR A MANO (nombres distintos — puede ser la misma persona o un buzón/teléfono compartido) ---');

            foreach ($needsReview as $value => $persons) {
                $this->printGroup($value, $persons, false);
            }
        }

        $this->newLine();
    }

    protected function printGroup(string $value, array $persons, bool $suggestMergeCommand): void
    {
        $this->newLine();
        $this->line("  {$value}");

        foreach ($persons as $person) {
            $this->line("    persons.id={$person->id} \"{$person->name}\" ({$person->leads_count} lead(s))");
        }

        if (! $suggestMergeCommand) {
            return;
        }

        /**
         * A real name beats leads/id every time: without this, a group like
         * "WhatsApp 5551234" (1 placeholder lead) vs "Alexa Gómez" (1 real
         * lead) tied on lead count and picked the lower id — which happened
         * to be the placeholder — as the one to keep.
         */
        $keep = collect($persons)->sortByDesc(fn ($p) => [
            $this->isPlaceholderName($p->name) ? 0 : 1,
            $p->leads_count,
            -$p->id,
        ])->first();
        $merge = collect($persons)->reject(fn ($p) => $p->id === $keep->id)->pluck('id')->implode(' ');

        $this->line("    sugerido: php artisan crm:merge-persons {$keep->id} {$merge}");
    }

    /**
     * Same person if the names match once case/accents/extra spacing are
     * normalized away, or if either side is a placeholder — a contact
     * created with no real name (blank, "Sin nombre", or the raw phone
     * number/"WhatsApp <number>" that passive capture falls back to when it
     * has nothing better).
     */
    protected function looksLikeSamePerson(string $value, array $persons): bool
    {
        $normalized = array_map(fn ($p) => $this->normalizeName($p->name), $persons);

        if (count(array_unique($normalized)) === 1) {
            return true;
        }

        foreach ($persons as $person) {
            if ($this->isPlaceholderName($person->name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * `iconv(..., 'ASCII//TRANSLIT//IGNORE', ...)` was tried here first and
     * dropped — its transliteration is locale/OS-dependent and, on this
     * codebase's own dev environment, turned "é" into "'e" instead of "e"
     * (i.e. "Pérez" became "p'erez"), which would have sent plenty of
     * genuinely-matching Spanish names into "revisar a mano" instead of
     * "alta confianza". A fixed character map has no such variance.
     */
    protected const ACCENTS = [
        'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a',
        'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
        'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o',
        'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
        'ñ' => 'n', 'ç' => 'c',
    ];

    protected function normalizeName(string $name): string
    {
        $name = trim(preg_replace('/\s+/', ' ', $name));
        $name = mb_strtolower($name);

        return strtr($name, self::ACCENTS);
    }

    protected function isPlaceholderName(string $name): bool
    {
        $normalized = trim($name);

        if ($normalized === '' || mb_strtolower($normalized) === 'sin nombre') {
            return true;
        }

        // Just digits (raw phone number), or "WhatsApp <digits>".
        return (bool) preg_match('/^(whatsapp\s*)?\+?\d[\d\s-]*$/i', $normalized);
    }
}
