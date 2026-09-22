<?php

use Webkul\Contact\Models\Organization;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\Lead\Repositories\PipelineRepository;
use Webkul\Lead\Repositories\TypeRepository;

/**
 * The reporting feed used to emit only id/name/emails/phones for a Lead's
 * contact, so the cédula (`numero_documento`) and the company never reached
 * the external reports even when the Person had them on file. Fresh fixtures
 * are created and torn down in `finally` — the suite runs on the real dev DB.
 */
it('exposes the contact document number and organization on the reporting feed', function () {
    $token = getDefaultAdmin()->createToken('test-reports-contact', ['*'])->plainTextToken;

    $organization = Organization::create([
        'name' => 'Empresa reporte '.uniqid(),
        'entity_type' => 'organizations',
    ]);

    $person = app(PersonRepository::class)->create([
        'name' => 'Contacto reporte '.uniqid(),
        'emails' => [['value' => uniqid().'@example.com', 'label' => 'work']],
        'organization_id' => $organization->id,
        'numero_documento' => '1032456789',
        'entity_type' => 'persons',
        'user_id' => getDefaultAdmin()->id,
    ]);

    $pipeline = app(PipelineRepository::class)->getDefaultPipeline();

    $lead = app(LeadRepository::class)->create([
        'title' => 'Lead reporte contacto '.uniqid(),
        'lead_value' => 1,
        'status' => 1,
        'user_id' => getDefaultAdmin()->id,
        'lead_pipeline_id' => $pipeline->id,
        'lead_pipeline_stage_id' => $pipeline->stages->first()->id,
        'lead_type_id' => app(TypeRepository::class)->first()->id,
        'entity_type' => 'leads',
        'person' => ['id' => $person->id],
    ]);

    try {
        // Newest first, so the fixture is on page 1.
        $row = collect(
            test()->getJson('/api/reports/leads?per_page=50', [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer '.$token,
            ])->assertOk()->json('data')
        )->firstWhere('id', $lead->id);

        expect($row)->not->toBeNull();
        expect($row['contact']['document_number'])->toBe('1032456789');
        expect($row['contact']['organization']['id'])->toBe($organization->id);
        expect($row['contact']['organization']['name'])->toBe($organization->name);
    } finally {
        $lead->delete();
        $person->delete();
        $organization->delete();
        getDefaultAdmin()->tokens()->where('name', 'test-reports-contact')->delete();
    }
});

it('reports null document number and organization for a contact that has neither', function () {
    $token = getDefaultAdmin()->createToken('test-reports-contact', ['*'])->plainTextToken;

    $person = app(PersonRepository::class)->create([
        'name' => 'Contacto sin datos '.uniqid(),
        'emails' => [['value' => uniqid().'@example.com', 'label' => 'work']],
        'entity_type' => 'persons',
        'user_id' => getDefaultAdmin()->id,
    ]);

    $pipeline = app(PipelineRepository::class)->getDefaultPipeline();

    $lead = app(LeadRepository::class)->create([
        'title' => 'Lead reporte sin datos '.uniqid(),
        'lead_value' => 1,
        'status' => 1,
        'user_id' => getDefaultAdmin()->id,
        'lead_pipeline_id' => $pipeline->id,
        'lead_pipeline_stage_id' => $pipeline->stages->first()->id,
        'lead_type_id' => app(TypeRepository::class)->first()->id,
        'entity_type' => 'leads',
        'person' => ['id' => $person->id],
    ]);

    try {
        $row = collect(
            test()->getJson('/api/reports/leads?per_page=50', [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer '.$token,
            ])->assertOk()->json('data')
        )->firstWhere('id', $lead->id);

        expect($row)->not->toBeNull();
        expect($row['contact'])->toHaveKey('document_number');
        expect($row['contact']['document_number'])->toBeNull();
        expect($row['contact']['organization'])->toBeNull();
    } finally {
        $lead->delete();
        $person->delete();
        getDefaultAdmin()->tokens()->where('name', 'test-reports-contact')->delete();
    }
});
