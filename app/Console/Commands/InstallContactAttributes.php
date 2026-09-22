<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Webkul\Attribute\Repositories\AttributeRepository;

/**
 * Creates custom fields on Persons (Contacts) that have no native Krayin
 * equivalent — currently just the Colombian ID number ("cédula"), needed on
 * both PRODERI and ACOFICUM installs.
 *
 * Idempotent, same reasoning as InstallSalesAttributes: this runs on two
 * separate databases, and re-running it must not touch a field that already
 * exists.
 */
class InstallContactAttributes extends Command
{
    protected $signature = 'crm:install-contact-attributes';

    protected $description = 'Create the custom fields on Persons/Contacts (idempotent)';

    protected function definitions(): array
    {
        return [
            [
                'code' => 'numero_documento',
                'name' => 'Numero de Documento',
                'type' => 'text',
            ],
        ];
    }

    public function handle(AttributeRepository $attributes): int
    {
        $created = 0;

        foreach ($this->definitions() as $definition) {
            $existing = $attributes->findOneWhere([
                'code' => $definition['code'],
                'entity_type' => 'persons',
            ]);

            if ($existing) {
                $this->line("  = {$definition['code']} (ya existe, sin cambios)");

                continue;
            }

            $attributes->create([
                'code' => $definition['code'],
                'name' => $definition['name'],
                'type' => $definition['type'],
                'entity_type' => 'persons',
                'is_required' => 0,
                'is_unique' => 0,
                'quick_add' => 0,
                'is_user_defined' => 1,
            ]);

            $this->info("  + {$definition['code']} ({$definition['type']})");
            $created++;
        }

        $this->newLine();
        $this->info("Campos creados: {$created}");

        return self::SUCCESS;
    }
}
