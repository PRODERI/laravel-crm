<?php

use Webkul\Contact\Models\Organization;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\Lead\Models\Lead;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\Lead\Repositories\PipelineRepository;
use Webkul\Lead\Repositories\TypeRepository;

/**
 * Organización and Número de Documento are editable straight from the Lead form even when the
 * linked Person already exists (e.g. a contact auto-created from an inbound WhatsApp message) —
 * see LeadRepository::syncPersonFieldsEditableFromLead(). Before this fix, editing an existing
 * Person's fields from a Lead was a no-op: LeadRepository::create()/update() only looked the
 * Person up by id and never persisted anything else about it.
 *
 * Runs against the real dev database like the rest of the suite (no RefreshDatabase) — fixtures
 * are created fresh and torn down in `finally`.
 */
function createLeadWithExistingPerson(): array
{
    $person = app(PersonRepository::class)->create([
        'name' => 'Contacto de prueba '.uniqid(),
        'emails' => [['value' => uniqid().'@example.com', 'label' => 'work']],
        'entity_type' => 'persons',
        'user_id' => getDefaultAdmin()->id,
    ]);

    $pipeline = app(PipelineRepository::class)->getDefaultPipeline();

    $lead = app(LeadRepository::class)->create([
        'title' => 'Lead con contacto existente '.uniqid(),
        'lead_value' => 1000,
        'status' => 1,
        'user_id' => getDefaultAdmin()->id,
        'lead_pipeline_id' => $pipeline->id,
        'lead_pipeline_stage_id' => $pipeline->stages->first()->id,
        'lead_type_id' => app(TypeRepository::class)->first()->id,
        'entity_type' => 'leads',
        'person' => ['id' => $person->id],
    ]);

    return [$lead, $person];
}

function deleteLeadWithPersonFixture(Lead $lead, $person, ?Organization $organization = null): void
{
    $lead->delete();
    $person->delete();
    $organization?->delete();
}

it('persists organization_id and numero_documento onto an existing Person edited from the Lead form', function () {
    [$lead, $person] = createLeadWithExistingPerson();

    $organization = Organization::create([
        'name' => 'Empresa de prueba '.uniqid(),
        'entity_type' => 'organizations',
    ]);

    try {
        $originalUserId = $person->user_id;
        $originalEmails = $person->emails;

        app(LeadRepository::class)->update([
            'title' => $lead->title,
            'entity_type' => 'leads',
            'person' => [
                'id' => $person->id,
                'organization_id' => $organization->id,
                'numero_documento' => '123456789',
            ],
        ], $lead->id);

        $person = app(PersonRepository::class)->findOrFail($person->id);

        expect($person->organization_id)->toBe($organization->id);
        expect($person->numero_documento)->toBe('123456789');

        // The fields the Lead form does NOT expose must survive untouched.
        expect($person->user_id)->toBe($originalUserId);
        // toEqual, not toBe: the round trip through the JSON-backed attribute value store
        // doesn't preserve key order, only the data.
        expect($person->emails)->toEqual($originalEmails);
    } finally {
        deleteLeadWithPersonFixture($lead, $person, $organization);
    }
});

/**
 * "Agregar como nuevo" in the organization lookup has no id to post, only a
 * name. This is the path the salesperson actually used — and the one that
 * silently saved nothing.
 */
it('creates and links an organization typed as new from the Lead form', function () {
    [$lead, $person] = createLeadWithExistingPerson();

    $organizationName = 'Empresa nueva desde lead '.uniqid();
    $organization = null;

    try {
        app(LeadRepository::class)->update([
            'title' => $lead->title,
            'entity_type' => 'leads',
            'person' => [
                'id' => $person->id,
                'organization_id' => '',
                'organization_name' => $organizationName,
            ],
        ], $lead->id);

        $organization = Organization::where('name', $organizationName)->first();
        $person = app(PersonRepository::class)->findOrFail($person->id);

        expect($organization)->not->toBeNull();
        expect($person->organization_id)->toBe($organization->id);
    } finally {
        deleteLeadWithPersonFixture($lead, $person, $organization);
    }
});

/**
 * The hidden input that carries that name has to be in the Lead form at all
 * — it is what was missing.
 */
it('renders the organization_name carrier in the Lead form', function () {
    [$lead, $person] = createLeadWithExistingPerson();

    try {
        test()->actingAs(getDefaultAdmin())
            ->get(route('admin.leads.edit', $lead->id))
            ->assertOk()
            ->assertSee('person[organization_name]', false);
    } finally {
        deleteLeadWithPersonFixture($lead, $person);
    }
});

it('leaves an existing Person untouched when the Lead update carries no editable person fields', function () {
    [$lead, $person] = createLeadWithExistingPerson();

    try {
        $originalUserId = $person->user_id;

        app(LeadRepository::class)->update([
            'title' => $lead->title,
            'entity_type' => 'leads',
            'person' => [
                'id' => $person->id,
            ],
        ], $lead->id);

        $person = app(PersonRepository::class)->findOrFail($person->id);

        expect($person->user_id)->toBe($originalUserId);
        expect($person->organization_id)->toBeNull();
    } finally {
        deleteLeadWithPersonFixture($lead, $person);
    }
});
