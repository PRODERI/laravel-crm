<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Webkul\Contact\Models\Person;

/**
 * Scans every Person for an email or phone shared with another Person —
 * the same situation found manually for Fabián López (persons.id 1413/1414).
 * Read-only: reports pairs to review, does not touch data. Feed the ids it
 * prints to `crm:merge-persons` once you've picked which one to keep.
 */
class FindDuplicatePersons extends Command
{
    protected $signature = 'crm:find-duplicate-persons';

    protected $description = 'List every email/phone shared by more than one Person (read-only)';

    public function handle(): int
    {
        $people = Person::all(['id', 'name', 'emails', 'contact_numbers']);

        $this->reportDuplicates($people, 'emails', 'Correos duplicados');
        $this->reportDuplicates($people, 'contact_numbers', 'Teléfonos duplicados');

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

        $this->info("{$title}: ".count($duplicates));

        foreach ($duplicates as $value => $persons) {
            $this->newLine();
            $this->line("  {$value}");

            foreach ($persons as $person) {
                $this->line("    persons.id={$person->id} \"{$person->name}\"");
            }
        }

        $this->newLine();
    }
}
