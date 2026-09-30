<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Webkul\Lead\Models\Lead;
use Webkul\Lead\Models\Product as LeadProduct;

/**
 * Asigna productos a Leads Ganados a partir de un CSV exportado de Krayin
 * (columnas "ID" y "Asunto") y un mapa `asunto => product_id` en JSON.
 *
 * Flujo:
 *   1. `--list`: imprime los productos existentes (id, nombre) y los Asuntos
 *      distintos del CSV con su conteo, para armar el mapa.
 *   2. Dry-run (por defecto) con `--map=mapa.json`: reporta qué haría.
 *   3. `--commit`: escribe.
 *
 * El precio de la línea es el `lead_value` actual del Lead (cantidad 1), así
 * los totales del Lead no cambian. Los Leads que ya tienen productos se
 * saltan, salvo con `--replace`.
 */
class AssignLeadProducts extends Command
{
    protected $signature = 'crm:assign-lead-products
        {path : CSV exportado de Krayin (columnas ID y Asunto)}
        {--list : Solo listar productos y Asuntos distintos del CSV}
        {--map= : JSON {"Asunto exacto": product_id, ...}}
        {--replace : Reemplaza los productos de Leads que ya tienen}
        {--commit : Sin este flag, no se escribe nada (solo reporte)}';

    protected $description = 'Asigna productos a Leads del CSV según un mapa Asunto → product_id';

    public function handle(): int
    {
        $rows = $this->readCsv($this->argument('path'));

        if ($rows === null) {
            return self::FAILURE;
        }

        if ($this->option('list')) {
            return $this->listMode($rows);
        }

        $mapPath = $this->option('map');

        if (! $mapPath || ! is_file($mapPath)) {
            $this->error('Falta --map=archivo.json (o usa --list para armarlo).');

            return self::FAILURE;
        }

        $map = json_decode(file_get_contents($mapPath), true);

        if (! is_array($map)) {
            $this->error('El mapa no es un JSON válido.');

            return self::FAILURE;
        }

        $map = array_combine(array_map([$this, 'norm'], array_keys($map)), array_values($map));

        $catalog = DB::table('products')->get(['id', 'name', 'price']);
        $byName = $catalog->mapWithKeys(fn ($p) => [$this->norm($p->name) => $p->id])->all();
        $prices = $catalog->pluck('price', 'id')->all();

        // Cada valor del mapa puede ser un id, un nombre de producto o una lista de ellos.
        foreach ($map as $subject => $targets) {
            $ids = [];

            foreach ((array) $targets as $target) {
                $id = is_int($target) || ctype_digit((string) $target)
                    ? (int) $target
                    : ($byName[$this->norm((string) $target)] ?? null);

                if (! $id || ! isset($prices[$id])) {
                    $this->error("Producto inexistente en el mapa: '{$target}' (asunto '{$subject}')");

                    return self::FAILURE;
                }

                $ids[] = $id;
            }

            $map[$subject] = $ids;
        }

        $commit = (bool) $this->option('commit');
        $replace = (bool) $this->option('replace');

        $this->warn($commit ? '=== MODO COMMIT ===' : '=== DRY-RUN (usa --commit para aplicar) ===');

        $assigned = $hasProducts = $missingLead = 0;
        $unmapped = [];

        foreach ($rows as $row) {
            $key = $this->norm($row['Asunto'] ?? '');

            if (! isset($map[$key])) {
                $unmapped[$row['Asunto'] ?? ''] = ($unmapped[$row['Asunto'] ?? ''] ?? 0) + 1;

                continue;
            }

            $lead = Lead::find((int) $row['ID']);

            if (! $lead) {
                $missingLead++;
                $this->warn("  lead #{$row['ID']} no existe en esta BD");

                continue;
            }

            if ($lead->products()->exists() && ! $replace) {
                $hasProducts++;

                continue;
            }

            $assigned++;

            if ($commit) {
                DB::transaction(function () use ($lead, $map, $key, $prices) {
                    $lead->products()->delete();

                    $ids = $map[$key];
                    $total = (float) $lead->lead_value;
                    $weight = array_sum(array_map(fn ($id) => (float) $prices[$id], $ids));

                    foreach ($ids as $id) {
                        // Con varios productos, el valor del Lead se reparte según el precio de catálogo.
                        $price = count($ids) === 1
                            ? $total
                            : round($total * ($weight > 0 ? (float) $prices[$id] / $weight : 1 / count($ids)), 2);

                        LeadProduct::create([
                            'lead_id' => $lead->id,
                            'product_id' => $id,
                            'quantity' => 1,
                            'price' => $price,
                            'amount' => $price,
                        ]);
                    }
                });
            }
        }

        $this->newLine();
        $this->info("Asignados: {$assigned}");
        $this->info("Ya tenían productos (saltados): {$hasProducts}");
        $this->info("Lead no encontrado: {$missingLead}");

        if ($unmapped) {
            $this->error('Asuntos SIN mapear (leads sin tocar):');
            foreach ($unmapped as $subject => $n) {
                $this->line("  {$n}\t{$subject}");
            }
        }

        if (! $commit) {
            $this->warn('Nada se escribió. Vuelve a correr con --commit para aplicar.');
        }

        return self::SUCCESS;
    }

    protected function listMode(array $rows): int
    {
        $this->info('PRODUCTOS EN ESTA BD');
        $this->table(
            ['id', 'nombre', 'sku', 'precio'],
            DB::table('products')->orderBy('id')->get(['id', 'name', 'sku', 'price'])
                ->map(fn ($p) => (array) $p)->all()
        );

        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['Asunto'] ?? ''] = ($counts[$row['Asunto'] ?? ''] ?? 0) + 1;
        }
        arsort($counts);

        $this->info('ASUNTOS DISTINTOS DEL CSV');
        $this->table(['leads', 'asunto'], array_map(fn ($s, $n) => [$n, $s], array_keys($counts), $counts));

        return self::SUCCESS;
    }

    /** @return array<int,array<string,string>>|null */
    protected function readCsv(string $path): ?array
    {
        if (! is_file($path)) {
            $this->error("No existe: {$path}");

            return null;
        }

        $h = fopen($path, 'r');
        $bom = fread($h, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($h);
        }

        $header = fgetcsv($h);
        $rows = [];

        while (($r = fgetcsv($h)) !== false) {
            if (count($r) === count($header)) {
                $rows[] = array_combine($header, $r);
            }
        }

        fclose($h);

        return $rows;
    }

    /** Compara Asuntos sin depender de mayúsculas, acentos ni espacios extra. */
    protected function norm(string $s): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', \Illuminate\Support\Str::ascii($s))));
    }
}
