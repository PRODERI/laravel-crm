<?php

use Illuminate\Support\Facades\Artisan;
use Webkul\Contact\Models\Person;
use Webkul\Lead\Models\Lead;

/**
 * Corre contra la base de dev real, como el resto de la suite (ver
 * LeadReportApiTest). Cada fila de prueba usa un bitrix_deal_id "TEST-*"
 * único para poder limpiarla después sin tocar datos reales; el pipeline,
 * los usuarios (Daniel Arroyo / Mariana Marquez), los orígenes y los
 * atributos que el comando crea la primera vez que corre quedan (son
 * idempotentes y los necesita cualquier import real posterior).
 */
function bitrixCsvFixture(array $rows): string
{
    $header = [
        'ID', 'Etapa', 'Responsable', 'Nombre de la negociación', 'Origen',
        'Ingreso', 'Moneda', 'Contacto', 'Creado', 'Modificado',
        'Fecha de cierre', 'Fecha de la Venta', 'Descripción del evento',
        'Contacto: E-mail del trabajo', 'Contacto: Móvil',
    ];

    $path = tempnam(sys_get_temp_dir(), 'bitrix_test_').'.csv';
    $fh = fopen($path, 'w');
    fwrite($fh, "\xEF\xBB\xBF");
    fputcsv($fh, $header, ';');

    foreach ($rows as $row) {
        fputcsv($fh, array_map(fn ($col) => $row[$col] ?? '', $header), ';');
    }

    fclose($fh);

    return $path;
}

function runImport(string $path): int
{
    return Artisan::call('crm:import-bitrix-leads', ['path' => $path, '--commit' => true]);
}

function leadByBitrixId(string $bitrixId): ?Lead
{
    return Lead::whereHas('attribute_values', function ($q) use ($bitrixId) {
        $q->whereHas('attribute', fn ($q2) => $q2->where('code', 'bitrix_deal_id'))
            ->where('text_value', $bitrixId);
    })->first();
}

afterEach(function () {
    $ids = Lead::whereHas('attribute_values', function ($q) {
        $q->whereHas('attribute', fn ($q2) => $q2->where('code', 'bitrix_deal_id'))
            ->where('text_value', 'like', 'TEST-%');
    })->pluck('id');

    foreach ($ids as $id) {
        Lead::find($id)?->delete();
    }

    Person::where('name', 'TEST IMPORT FIXTURE')->get()->each->delete();
});

it('interpreta una fecha en formato d/m/Y h:i:s a', function () {
    $path = bitrixCsvFixture([[
        'ID' => 'TEST-DMY-0001',
        'Etapa' => 'CERRADO GANADO',
        'Responsable' => 'Daniel Arroyo',
        'Nombre de la negociación' => 'Fixture DMY',
        'Ingreso' => '100000',
        'Contacto' => 'TEST IMPORT FIXTURE',
        'Creado' => '15/09/2026 10:00:00 am',
        'Fecha de cierre' => '15/09/2026',
        'Fecha de la Venta' => '15/09/2026',
    ]]);

    runImport($path);

    $lead = leadByBitrixId('TEST-DMY-0001');

    expect($lead)->not->toBeNull();
    expect($lead->fecha_venta)->toBe('2026-09-15');
    expect($lead->closed_at->toDateString())->toBe('2026-09-15');
});

it('interpreta una fecha en formato ISO (Y-m-d)', function () {
    $path = bitrixCsvFixture([[
        'ID' => 'TEST-ISO-0001',
        'Etapa' => 'CERRADO GANADO',
        'Responsable' => 'Daniel Arroyo',
        'Nombre de la negociación' => 'Fixture ISO',
        'Ingreso' => '100000',
        'Contacto' => 'TEST IMPORT FIXTURE',
        'Creado' => '2026-09-18 15:28:18',
        'Fecha de cierre' => '2026-09-18',
        'Fecha de la Venta' => '2026-09-18',
    ]]);

    runImport($path);

    $lead = leadByBitrixId('TEST-ISO-0001');

    expect($lead)->not->toBeNull();
    expect($lead->fecha_venta)->toBe('2026-09-18');
    expect($lead->closed_at->toDateString())->toBe('2026-09-18');
    expect($lead->created_at->toDateString())->toBe('2026-09-18');
});

it('falla la fila con un error visible en vez de dejar la fecha en null', function () {
    $path = bitrixCsvFixture([[
        'ID' => 'TEST-INVALIDA-0001',
        'Etapa' => 'CERRADO GANADO',
        'Responsable' => 'Daniel Arroyo',
        'Nombre de la negociación' => 'Fixture fecha invalida',
        'Ingreso' => '100000',
        'Contacto' => 'TEST IMPORT FIXTURE',
        'Creado' => '15/09/2026 10:00:00 am',
        'Fecha de cierre' => '15 de septiembre de 2026',
        'Fecha de la Venta' => '15/09/2026',
    ]]);

    $exitCode = runImport($path);

    expect($exitCode)->not->toBe(0);
    expect(Artisan::output())->toContain('columna "Fecha de cierre"');
    expect(leadByBitrixId('TEST-INVALIDA-0001'))->toBeNull();
});

it('actualiza el lead existente en vez de duplicarlo cuando el bitrix_deal_id ya existe', function () {
    $path = bitrixCsvFixture([[
        'ID' => 'TEST-EXISTENTE-0001',
        'Etapa' => 'BANDEJA DE ENTRADA',
        'Responsable' => 'Daniel Arroyo',
        'Nombre de la negociación' => 'Fixture antes de ganar',
        'Ingreso' => '100000',
        'Contacto' => 'TEST IMPORT FIXTURE',
        'Creado' => '01/09/2026 10:00:00 am',
    ]]);

    runImport($path);

    $path2 = bitrixCsvFixture([[
        'ID' => 'TEST-EXISTENTE-0001',
        'Etapa' => 'CERRADO GANADO',
        'Responsable' => 'Daniel Arroyo',
        'Nombre de la negociación' => 'Fixture ya ganada',
        'Ingreso' => '250000',
        'Contacto' => 'TEST IMPORT FIXTURE',
        'Creado' => '01/09/2026 10:00:00 am',
        'Fecha de cierre' => '20/09/2026',
        'Fecha de la Venta' => '20/09/2026',
    ]]);

    runImport($path2);

    $count = Lead::whereHas('attribute_values', function ($q) {
        $q->whereHas('attribute', fn ($q2) => $q2->where('code', 'bitrix_deal_id'))
            ->where('text_value', 'TEST-EXISTENTE-0001');
    })->count();

    expect($count)->toBe(1);

    $lead = leadByBitrixId('TEST-EXISTENTE-0001');
    expect($lead->title)->toBe('Fixture ya ganada');
    expect((float) $lead->lead_value)->toBe(250000.0);
    expect($lead->fecha_venta)->toBe('2026-09-20');
});

it('crea un lead nuevo cuando el bitrix_deal_id no existe todavía', function () {
    expect(leadByBitrixId('TEST-NUEVO-0001'))->toBeNull();

    $path = bitrixCsvFixture([[
        'ID' => 'TEST-NUEVO-0001',
        'Etapa' => 'CERRADO GANADO',
        'Responsable' => 'Mariana Marquez',
        'Nombre de la negociación' => 'Fixture nueva',
        'Ingreso' => '100000',
        'Contacto' => 'TEST IMPORT FIXTURE',
        'Creado' => '15/09/2026 10:00:00 am',
        'Fecha de cierre' => '15/09/2026',
        'Fecha de la Venta' => '15/09/2026',
    ]]);

    runImport($path);

    expect(leadByBitrixId('TEST-NUEVO-0001'))->not->toBeNull();
});
