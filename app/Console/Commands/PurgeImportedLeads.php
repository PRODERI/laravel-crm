<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Removes what crm:import-bitrix-leads / crm:import-proderi-leads created, so
 * an import can be redone from scratch. Scoped to the imported records only —
 * a Lead is "imported" when it carries a `bitrix_deal_id`, a Person when it
 * carries a `bitrix_contact_id` (or the synthetic unique_id the importer
 * gives contacts that have neither email nor phone). Anything created by hand
 * is left alone, and so is an imported Person that also has a hand-made Lead.
 *
 * Deleting rows is not enough: Krayin keeps custom values in `attribute_values`
 * with no foreign key to the record, so they are removed explicitly. Left
 * behind, an orphaned email or phone value keeps rejecting that same contact
 * as a duplicate when it is imported again.
 */
class PurgeImportedLeads extends Command
{
    protected $signature = 'crm:purge-imported-leads {--commit : Sin este flag, solo cuenta lo que se borraría}';

    protected $description = 'Borra los Leads y Personas creados por los importadores de Bitrix24 (dry-run por defecto)';

    public function handle(): int
    {
        $leadIds = $this->idsWithAttribute('leads', 'bitrix_deal_id');

        $personIds = array_values(array_unique([
            ...$this->idsWithAttribute('persons', 'bitrix_contact_id'),
            ...DB::table('persons')->where('unique_id', 'like', '%|bitrix:deal:%')->pluck('id')->all(),
        ]));

        // An imported Person that also has a Lead we did not import must stay.
        $kept = $personIds
            ? DB::table('leads')
                ->whereIn('person_id', $personIds)
                ->whereNotIn('id', $leadIds ?: [0])
                ->distinct()
                ->pluck('person_id')
                ->all()
            : [];

        $personIds = array_values(array_diff($personIds, $kept));

        $this->warn($this->option('commit')
            ? '=== MODO COMMIT: se van a borrar datos ==='
            : '=== MODO DRY-RUN: solo cuenta, nada se borra (usa --commit para aplicar) ===');

        $this->line('Leads importados:   '.count($leadIds));
        $this->line('Personas importadas: '.count($personIds));

        if ($kept) {
            $this->warn('Personas importadas que se conservan por tener un Lead que no se importó: '.count($kept));
        }

        $this->line('Total actual — leads: '.DB::table('leads')->count().', personas: '.DB::table('persons')->count());

        if (! $this->option('commit')) {
            return self::SUCCESS;
        }

        if (! $leadIds && ! $personIds) {
            $this->info('No hay nada que borrar.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($leadIds, $personIds) {
            foreach (array_chunk($leadIds, 500) as $chunk) {
                DB::table('attribute_values')->where('entity_type', 'leads')->whereIn('entity_id', $chunk)->delete();
                DB::table('leads')->whereIn('id', $chunk)->delete();
            }

            // Leads first: leads.person_id is ON DELETE RESTRICT.
            foreach (array_chunk($personIds, 500) as $chunk) {
                DB::table('attribute_values')->where('entity_type', 'persons')->whereIn('entity_id', $chunk)->delete();
                DB::table('persons')->whereIn('id', $chunk)->delete();
            }
        });

        $this->info('Borrado. Quedan — leads: '.DB::table('leads')->count().', personas: '.DB::table('persons')->count());

        return self::SUCCESS;
    }

    /** @return int[] ids of the records of $entityType that hold a value for the attribute $code */
    private function idsWithAttribute(string $entityType, string $code): array
    {
        $attributeId = DB::table('attributes')->where('code', $code)->where('entity_type', $entityType)->value('id');

        if (! $attributeId) {
            return [];
        }

        return DB::table('attribute_values')
            ->where('entity_type', $entityType)
            ->where('attribute_id', $attributeId)
            ->pluck('entity_id')
            ->all();
    }
}
