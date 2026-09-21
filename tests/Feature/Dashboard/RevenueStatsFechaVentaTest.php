<?php

use Webkul\Lead\Models\Lead;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\Lead\Repositories\PipelineRepository;
use Webkul\Lead\Repositories\TypeRepository;

/**
 * "Ingresos Ganados" del Tablero (revenue-stats) debe sumar por
 * `fecha_venta`, no por `created_at` — ver conversación 2026-09-22: un lead
 * puede haberse creado meses antes de venderse.
 */
function createWonLead(string $createdAt, string $fechaVenta, float $valor, string $title): Lead
{
    $pipeline = app(PipelineRepository::class)->getDefaultPipeline();
    $stage = $pipeline->stages->firstWhere('code', 'won');

    $lead = app(LeadRepository::class)->create([
        'title' => $title,
        'lead_value' => $valor,
        'status' => 1,
        'user_id' => getDefaultAdmin()->id,
        'lead_pipeline_id' => $pipeline->id,
        'lead_pipeline_stage_id' => $stage->id,
        'lead_type_id' => app(TypeRepository::class)->first()->id,
        'entity_type' => 'leads',
        'fecha_venta' => $fechaVenta,
    ]);

    $lead->newQuery()->where('id', $lead->id)->update(['created_at' => $createdAt]);

    return $lead;
}

afterEach(function () {
    Lead::where('title', 'like', 'TEST REVENUE STATS%')->get()->each->delete();
});

it('no suma un lead creado fuera del rango cuya fecha_venta tampoco cae en el rango', function () {
    // AbstractReporting lee request('start')/request('end') una sola vez en
    // el constructor — dos llamadas HTTP dentro de un mismo test reusan el
    // mismo Application y la segunda no refresca esas fechas (bug propio
    // de Krayin, ajeno a este cambio, que nunca se manifiesta en producción
    // real porque ahi cada request HTTP es un proceso nuevo). Por eso este
    // caso y el siguiente van en tests separados, no como dos llamadas
    // seguidas en el mismo test.
    createWonLead('2026-01-05 10:00:00', '2026-09-10', 500000, 'TEST REVENUE STATS fecha_venta septiembre');

    $enero = test()->actingAs(getDefaultAdmin())
        ->getJson('/admin/dashboard/stats?type=revenue-stats&start=2026-01-01&end=2026-01-31')
        ->assertOk();

    expect((float) $enero->json('statistics.total_won_revenue.current'))->toBe(0.0);
});

it('suma Ingresos Ganados por fecha_venta, no por created_at', function () {
    // Mismo lead que el test anterior: creado en enero, vendido en
    // septiembre — solo debe contar en el rango de septiembre.
    createWonLead('2026-01-05 10:00:00', '2026-09-10', 500000, 'TEST REVENUE STATS fecha_venta septiembre');

    $septiembre = test()->actingAs(getDefaultAdmin())
        ->getJson('/admin/dashboard/stats?type=revenue-stats&start=2026-09-01&end=2026-09-30')
        ->assertOk();

    expect((float) $septiembre->json('statistics.total_won_revenue.current'))->toBe(500000.0);
});

it('no duplica el total cuando el lead tiene otros atributos personalizados cargados', function () {
    // Este caso reproduce el bug real que se encontro al construir el
    // filtro: joinear attribute_values solo por entity_id (sin fijar
    // tambien attribute_id) multiplicaba cada lead ganado por cada uno de
    // sus atributos personalizados.
    $lead = createWonLead('2026-09-01 10:00:00', '2026-09-10', 500000, 'TEST REVENUE STATS sin duplicar');

    app(\Webkul\Lead\Repositories\LeadRepository::class)->update([
        'entity_type' => 'leads',
        'ref_epayco' => 'ABC123',
        'comentario' => 'comentario de prueba',
    ], $lead->id);

    $response = test()->actingAs(getDefaultAdmin())
        ->getJson('/admin/dashboard/stats?type=revenue-stats&start=2026-09-01&end=2026-09-30')
        ->assertOk();

    expect((float) $response->json('statistics.total_won_revenue.current'))->toBe(500000.0);
});
