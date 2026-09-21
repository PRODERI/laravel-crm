<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Webkul\Attribute\Repositories\AttributeRepository;

/**
 * Pinpoints why saving a Person fails with "The value has already been
 * taken." on `emails` or `contact_numbers` (both `is_unique` on `persons` by
 * default in Krayin) even though no other visible contact seems to use that
 * value.
 *
 * Krayin keeps a second copy of every attribute value in `attribute_values`
 * (mirroring the real `persons.emails`/`persons.contact_numbers` columns),
 * and the uniqueness check queries that mirror table, not `persons` directly.
 * If a duplicate contact was ever deleted by anything other than Eloquent's
 * own `delete()` (a raw DB statement, a past import/cleanup script), its
 * `attribute_values` rows can be left behind — invisible in Contactos >
 * Personas because the `persons` row is gone, but still counted here. This
 * command finds exactly that: every `attribute_values` row holding the given
 * value, and whether the `persons` row it points to still exists.
 */
class FindDuplicatePersonValue extends Command
{
    protected $signature = 'crm:find-duplicate-person-value {code : emails or contact_numbers} {value : the email or phone number to search for}';

    protected $description = 'Find every attribute_values row (including orphaned ones) holding a given email/phone on Persons';

    public function handle(AttributeRepository $attributes): int
    {
        $code = $this->argument('code');
        $value = $this->argument('value');

        $attribute = $attributes->findOneWhere([
            'code' => $code,
            'entity_type' => 'persons',
        ]);

        if (! $attribute) {
            $this->error("No existe un attribute '{$code}' para persons.");

            return self::FAILURE;
        }

        $rows = DB::table('attribute_values')
            ->where('attribute_id', $attribute->id)
            ->where('entity_type', 'persons')
            ->whereJsonContains('json_value', [['value' => $value]])
            ->get(['id', 'entity_id', 'json_value']);

        if ($rows->isEmpty()) {
            $this->info("Ninguna fila en attribute_values tiene ese valor guardado en '{$code}'.");

            return self::SUCCESS;
        }

        $this->info("Filas en attribute_values con {$code} = {$value}:");
        $this->newLine();

        foreach ($rows as $row) {
            $person = DB::table('persons')->where('id', $row->entity_id)->first(['id', 'name', $code]);

            if ($person) {
                $this->line("  attribute_values.id={$row->id} -> persons.id={$row->entity_id} \"{$person->name}\" (persons.{$code} actual: {$person->{$code}})");
            } else {
                $this->warn("  attribute_values.id={$row->id} -> persons.id={$row->entity_id} <<< ESTE CONTACTO YA NO EXISTE (fila huérfana) — esta es la que bloquea el guardado.");
            }
        }

        return self::SUCCESS;
    }
}
