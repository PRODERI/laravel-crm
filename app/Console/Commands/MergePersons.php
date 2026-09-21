<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Webkul\Contact\Repositories\PersonRepository;

/**
 * Merges duplicate Person records — the case this exists for: two contacts
 * created for the same real person (usually from two separate Lead/WebForm
 * submissions), each holding real Leads/Quotes/emails that must not be lost.
 *
 * Moves every record that points at the duplicate's `person_id` onto the
 * kept person first, then deletes the duplicate. Reassigning first matters:
 * `quotes.person_id` cascades on delete and `emails.person_id` nulls out on
 * delete, so deleting the duplicate without moving those first would destroy
 * quotes and orphan emails, not just "clean up" the duplicate.
 *
 * Safe to inspect before committing: run without --force first to see the
 * counts of what would move, with nothing written.
 */
class MergePersons extends Command
{
    protected $signature = 'crm:merge-persons
        {keep : ID of the person to keep}
        {merge* : ID(s) of the duplicate person(s) to merge into --keep and delete}
        {--force : Actually perform the merge. Without this flag, only shows what would happen.}';

    protected $description = 'Merge duplicate Person records into one, moving their Leads/Quotes/emails first';

    /**
     * Tables where a plain UPDATE is correct: one person per row, so the
     * duplicate's rows simply move to the kept person.
     */
    protected array $reassignTables = [
        'leads' => 'person_id',
        'quotes' => 'person_id',
        'emails' => 'person_id',
        'whatsapp_conversations' => 'person_id',
    ];

    /**
     * Pivot tables where a plain UPDATE could collide with a row the kept
     * person already has (e.g. both persons tagged "VIP"). Moved with
     * insertOrIgnore per distinct value instead, so nothing errors on a
     * shared tag/activity and nothing gets duplicated.
     */
    protected array $pivotTables = [
        'person_tags' => 'tag_id',
        'person_activities' => 'activity_id',
    ];

    public function handle(PersonRepository $persons): int
    {
        $keepId = (int) $this->argument('keep');
        $mergeIds = array_map('intval', $this->argument('merge'));

        if (in_array($keepId, $mergeIds, true)) {
            $this->error('--keep no puede estar también en la lista de --merge.');

            return self::FAILURE;
        }

        $keep = $persons->find($keepId);

        if (! $keep) {
            $this->error("No existe persons.id={$keepId}.");

            return self::FAILURE;
        }

        $dryRun = ! $this->option('force');

        if ($dryRun) {
            $this->warn('Modo simulación (no se escribe nada). Agregá --force para ejecutar de verdad.');
            $this->newLine();
        }

        foreach ($mergeIds as $mergeId) {
            $merge = $persons->find($mergeId);

            if (! $merge) {
                $this->warn("persons.id={$mergeId} no existe, se omite.");

                continue;
            }

            $this->line("Fusionando persons.id={$mergeId} \"{$merge->name}\" -> persons.id={$keepId} \"{$keep->name}\"");

            foreach ($this->reassignTables as $table => $column) {
                if (! Schema::hasTable($table)) {
                    continue;
                }

                $count = DB::table($table)->where($column, $mergeId)->count();

                $this->line("  {$table}: {$count} fila(s)".($dryRun ? '' : ' movidas'));

                if (! $dryRun && $count > 0) {
                    DB::table($table)->where($column, $mergeId)->update([$column => $keepId]);
                }
            }

            foreach ($this->pivotTables as $table => $otherColumn) {
                if (! Schema::hasTable($table)) {
                    continue;
                }

                $values = DB::table($table)->where('person_id', $mergeId)->pluck($otherColumn);

                $this->line("  {$table}: {$values->count()} fila(s)".($dryRun ? '' : ' movidas'));

                if (! $dryRun) {
                    foreach ($values as $value) {
                        DB::table($table)->insertOrIgnore([
                            'person_id' => $keepId,
                            $otherColumn => $value,
                        ]);
                    }
                }
            }

            if (! $dryRun) {
                // Cascades to the duplicate's own person_tags/person_activities
                // rows and its attribute_values (name, cédula, etc. — see
                // CustomAttribute::boot()). Leads/Quotes/emails/whatsapp
                // conversations are already moved above, so nothing real is
                // lost here.
                $persons->delete($mergeId);

                $this->info("  persons.id={$mergeId} eliminado.");
            }

            $this->newLine();
        }

        if ($dryRun) {
            $this->info('Nada se escribió. Volvé a correr con --force para aplicar la fusión.');
        }

        return self::SUCCESS;
    }
}
