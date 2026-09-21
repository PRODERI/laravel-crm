<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Webkul\Lead\Repositories\LeadRepository;

/**
 * Rellena `fecha_venta` en los Leads "Ganados" que no la tienen — 280 de 395
 * al 2026-09-21, casi todos migrados de Bitrix24 antes de que ese campo
 * existiera o se llenara. Necesario antes de que el Tablero y NúcleoBI
 * puedan sumar "Ingresos Ganados" por fecha de venta en vez de fecha de
 * creación (ver CLAUDE.md / conversación 2026-09-21): sin este backfill, el
 * cambio de cálculo haría desaparecer ~$205M de negociaciones reales del
 * reporte.
 *
 * Fuente del valor, en orden de preferencia (ningún Lead "Ganado" se deja
 * sin fecha_venta al terminar, salvo que no tenga ninguna de las dos):
 *   1. `closed_at` (fecha en que la etapa cambió a Ganado) — cubre 246/280.
 *   2. `created_at` (fecha de creación del Lead) — fallback para el resto.
 *
 * Dry-run por defecto (solo reporte); `--commit` para escribir.
 */
class BackfillFechaVenta extends Command
{
    protected $signature = 'crm:backfill-fecha-venta {--commit : Sin este flag, no se escribe nada (solo reporte)}';

    protected $description = 'Rellena fecha_venta en Leads Ganados que no la tienen, usando closed_at o created_at como fuente';

    public function __construct(protected LeadRepository $leadRepository)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $commit = (bool) $this->option('commit');

        $this->warn($commit
            ? '=== MODO COMMIT: se van a escribir datos ==='
            : '=== MODO DRY-RUN: solo reporte, nada se escribe (usa --commit para aplicar) ===');
        $this->newLine();

        $leads = $this->leadRepository
            ->resetModel()
            ->whereHas('stage', fn ($q) => $q->where('code', 'won'))
            ->get();

        $usedClosedAt = 0;
        $usedCreatedAt = 0;
        $skippedNoDate = 0;
        $alreadySet = 0;

        foreach ($leads as $lead) {
            if (filled($lead->fecha_venta)) {
                $alreadySet++;

                continue;
            }

            $source = null;
            $value = null;

            if (filled($lead->closed_at)) {
                $source = 'closed_at';
                $value = Carbon::parse($lead->closed_at);
            } elseif (filled($lead->created_at)) {
                $source = 'created_at';
                $value = Carbon::parse($lead->created_at);
            }

            if (! $value) {
                $skippedNoDate++;
                $this->warn("  lead #{$lead->id} ({$lead->title}): sin closed_at ni created_at, no se puede rellenar");

                continue;
            }

            $source === 'closed_at' ? $usedClosedAt++ : $usedCreatedAt++;

            if ($commit) {
                $this->leadRepository->update([
                    'entity_type' => 'leads',
                    'fecha_venta' => $value->toDateString(),
                ], $lead->id);
            }
        }

        $this->newLine();
        $this->info("Ya tenian fecha_venta (sin tocar): {$alreadySet}");
        $this->info("Rellenados con closed_at: {$usedClosedAt}");
        $this->info("Rellenados con created_at (fallback, closed_at vacio): {$usedCreatedAt}");

        if ($skippedNoDate > 0) {
            $this->error("Sin ninguna fecha disponible, quedan pendientes de revision manual: {$skippedNoDate}");
        }

        if (! $commit) {
            $this->newLine();
            $this->warn('Nada se escribio. Volve a correr con --commit para aplicar.');
        }

        return self::SUCCESS;
    }
}
