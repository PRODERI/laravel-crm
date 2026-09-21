<?php

use Webkul\Lead\Models\Lead;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\Lead\Repositories\PipelineRepository;
use Webkul\Lead\Repositories\TypeRepository;

/**
 * Verifica el filtro nuevo de "Fecha de Venta" (custom field `fecha_venta`,
 * EAV) tanto en la vista de lista (LeadDataGrid) como en el Kanban
 * (LeadController::get / applyDateRangeFilters) — ver conversación
 * 2026-09-22. Corre contra la base de dev real, como el resto de la suite.
 */
function createLeadWithFechaVenta(string $fechaVenta, string $title): Lead
{
    $pipeline = app(PipelineRepository::class)->getDefaultPipeline();
    $stage = $pipeline->stages->firstWhere('code', 'won') ?? $pipeline->stages->first();

    return app(LeadRepository::class)->create([
        'title' => $title,
        'lead_value' => 123456,
        'status' => 1,
        'user_id' => getDefaultAdmin()->id,
        'lead_pipeline_id' => $pipeline->id,
        'lead_pipeline_stage_id' => $stage->id,
        'lead_type_id' => app(TypeRepository::class)->first()->id,
        'entity_type' => 'leads',
        'fecha_venta' => $fechaVenta,
    ]);
}

afterEach(function () {
    Lead::where('title', 'like', 'TEST FECHA VENTA%')->get()->each->delete();
});

it('filtra el listado de leads por fecha_venta', function () {
    $dentro = createLeadWithFechaVenta('2026-09-10', 'TEST FECHA VENTA dentro del rango');
    $fuera = createLeadWithFechaVenta('2026-01-05', 'TEST FECHA VENTA fuera del rango');

    $response = test()->actingAs(getDefaultAdmin())
        ->getJson('/admin/leads?filters%5Bfecha_venta%5D%5B0%5D%5B0%5D=2026-09-01&filters%5Bfecha_venta%5D%5B0%5D%5B1%5D=2026-09-30', [
            'X-Requested-With' => 'XMLHttpRequest',
        ])
        ->assertOk();

    $ids = collect($response->json('records'))->pluck('id');

    expect($ids)->toContain($dentro->id);
    expect($ids)->not->toContain($fuera->id);
});

it('filtra el kanban por fecha_venta sin duplicar filas', function () {
    $pipeline = app(PipelineRepository::class)->getDefaultPipeline();

    $dentro = createLeadWithFechaVenta('2026-09-10', 'TEST FECHA VENTA kanban dentro');
    $fuera = createLeadWithFechaVenta('2026-01-05', 'TEST FECHA VENTA kanban fuera');

    $response = test()->actingAs(getDefaultAdmin())
        ->getJson("/admin/leads/get/{$pipeline->id}?fecha_venta%5B0%5D%5B0%5D=2026-09-01&fecha_venta%5B0%5D%5B1%5D=2026-09-30")
        ->assertOk();

    $allLeadIds = collect($response->json())
        ->flatMap(fn ($stage) => collect($stage['leads']['data'] ?? [])->pluck('id'));

    expect($allLeadIds)->toContain($dentro->id);
    expect($allLeadIds)->not->toContain($fuera->id);
    expect($allLeadIds->duplicates())->toBeEmpty();
});
