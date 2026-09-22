<?php

use Webkul\Lead\Models\Lead;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\Lead\Repositories\PipelineRepository;
use Webkul\Lead\Repositories\TypeRepository;
use Webkul\User\Models\User;

/**
 * Los dos graficos de "Ventas por Vendedor" del Tablero agrupan los leads
 * ganados por el usuario asignado, filtrando por `fecha_venta` igual que el
 * KPI de "Ingresos Ganados" — ver Reporting\Lead::getTopSalesPersons().
 *
 * Los rangos de fecha de estos tests son de principios de 2026 a proposito:
 * la base de desarrollo no usa RefreshDatabase y tiene ventas reales entre
 * junio y septiembre de 2026, que contaminarian los totales esperados.
 */
function createWonLeadForUser(int $userId, string $fechaVenta, float $valor, string $title): Lead
{
    $pipeline = app(PipelineRepository::class)->getDefaultPipeline();

    return app(LeadRepository::class)->create([
        'title' => $title,
        'lead_value' => $valor,
        'status' => 1,
        'user_id' => $userId,
        'lead_pipeline_id' => $pipeline->id,
        'lead_pipeline_stage_id' => $pipeline->stages->firstWhere('code', 'won')->id,
        'lead_type_id' => app(TypeRepository::class)->first()->id,
        'entity_type' => 'leads',
        'fecha_venta' => $fechaVenta,
    ]);
}

function otherSalesPerson(): User
{
    return User::where('id', '!=', getDefaultAdmin()->id)->firstOrFail();
}

afterEach(function () {
    Lead::where('title', 'like', 'TEST TOP SALES PERSONS%')->get()->each->delete();
});

it('agrupa el monto vendido por vendedor y lo ordena de mayor a menor', function () {
    $admin = getDefaultAdmin();
    $otro = otherSalesPerson();

    createWonLeadForUser($admin->id, '2026-01-10', 300000, 'TEST TOP SALES PERSONS admin a');
    createWonLeadForUser($admin->id, '2026-01-12', 200000, 'TEST TOP SALES PERSONS admin b');
    createWonLeadForUser($otro->id, '2026-01-11', 900000, 'TEST TOP SALES PERSONS otro');

    $estadisticas = test()->actingAs($admin)
        ->getJson('/admin/dashboard/stats?type=top-sales-persons-revenue&start=2026-01-01&end=2026-01-31')
        ->assertOk()
        ->json('statistics');

    expect($estadisticas)->toHaveCount(2);

    // El vendedor con mas dinero va primero, y las dos ventas del admin se
    // suman en una sola fila.
    expect($estadisticas[0]['id'])->toBe($otro->id)
        ->and((float) $estadisticas[0]['revenue'])->toBe(900000.0)
        ->and($estadisticas[0]['total_deals'])->toBe(1)
        ->and($estadisticas[1]['id'])->toBe($admin->id)
        ->and((float) $estadisticas[1]['revenue'])->toBe(500000.0)
        ->and($estadisticas[1]['total_deals'])->toBe(2);
});

it('ordena por cantidad de ventas cuando se pide el grafico de cantidad', function () {
    $admin = getDefaultAdmin();
    $otro = otherSalesPerson();

    // El admin vende menos dinero pero mas veces que el otro vendedor, asi
    // que el orden tiene que ser el inverso al del grafico de monto.
    createWonLeadForUser($admin->id, '2026-02-10', 100000, 'TEST TOP SALES PERSONS qty admin a');
    createWonLeadForUser($admin->id, '2026-02-11', 100000, 'TEST TOP SALES PERSONS qty admin b');
    createWonLeadForUser($admin->id, '2026-02-12', 100000, 'TEST TOP SALES PERSONS qty admin c');
    createWonLeadForUser($otro->id, '2026-02-13', 900000, 'TEST TOP SALES PERSONS qty otro');

    $estadisticas = test()->actingAs($admin)
        ->getJson('/admin/dashboard/stats?type=top-sales-persons-count&start=2026-02-01&end=2026-02-28')
        ->assertOk()
        ->json('statistics');

    expect($estadisticas)->toHaveCount(2);

    expect($estadisticas[0]['id'])->toBe($admin->id)
        ->and($estadisticas[0]['total_deals'])->toBe(3)
        ->and($estadisticas[1]['id'])->toBe($otro->id)
        ->and($estadisticas[1]['total_deals'])->toBe(1);
});

it('no cuenta un lead ganado cuya fecha_venta cae fuera del rango', function () {
    createWonLeadForUser(getDefaultAdmin()->id, '2026-01-10', 700000, 'TEST TOP SALES PERSONS fuera de rango');

    $estadisticas = test()->actingAs(getDefaultAdmin())
        ->getJson('/admin/dashboard/stats?type=top-sales-persons-revenue&start=2026-03-01&end=2026-03-31')
        ->assertOk()
        ->json('statistics');

    expect($estadisticas)->toBeEmpty();
});

it('no multiplica el monto cuando el lead tiene otros atributos personalizados', function () {
    // Mismo bug que cubre RevenueStatsFechaVentaTest: joinear
    // attribute_values sin fijar attribute_id duplicaba cada lead por cada
    // uno de sus atributos personalizados.
    $lead = createWonLeadForUser(getDefaultAdmin()->id, '2026-04-10', 400000, 'TEST TOP SALES PERSONS sin duplicar');

    app(LeadRepository::class)->update([
        'entity_type' => 'leads',
        'ref_epayco' => 'ABC123',
        'comentario' => 'comentario de prueba',
    ], $lead->id);

    $estadisticas = test()->actingAs(getDefaultAdmin())
        ->getJson('/admin/dashboard/stats?type=top-sales-persons-revenue&start=2026-04-01&end=2026-04-30')
        ->assertOk()
        ->json('statistics');

    expect($estadisticas)->toHaveCount(1)
        ->and((float) $estadisticas[0]['revenue'])->toBe(400000.0)
        ->and($estadisticas[0]['total_deals'])->toBe(1);
});
