<?php

namespace Webkul\Lead\Repositories;

use Carbon\Carbon;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Attribute\Repositories\AttributeRepository;
use Webkul\Attribute\Repositories\AttributeValueRepository;
use Webkul\Contact\Contracts\Person;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\Core\Eloquent\Repository;
use Webkul\Lead\Contracts\Lead;

class LeadRepository extends Repository
{
    /**
     * Searchable fields.
     */
    protected $fieldSearchable = [
        'title',
        'lead_value',
        'status',
        'user_id',
        'user.name',
        'person_id',
        'person.name',
        'lead_source_id',
        'lead_type_id',
        'lead_pipeline_id',
        'lead_pipeline_stage_id',
        'created_at',
        'closed_at',
        'expected_close_date',
    ];

    /**
     * Create a new repository instance.
     *
     * @return void
     */
    public function __construct(
        protected StageRepository $stageRepository,
        protected PersonRepository $personRepository,
        protected ProductRepository $productRepository,
        protected AttributeRepository $attributeRepository,
        protected AttributeValueRepository $attributeValueRepository,
        Container $container
    ) {
        parent::__construct($container);
    }

    /**
     * Specify model class name.
     *
     * @return mixed
     */
    public function model()
    {
        return Lead::class;
    }

    /**
     * Get leads query.
     *
     * @param  int  $pipelineId
     * @param  int  $pipelineStageId
     * @param  string  $term
     * @param  string  $createdAtRange
     * @return mixed
     */
    public function getLeadsQuery($pipelineId, $pipelineStageId, $term, $createdAtRange)
    {
        return $this->with([
            'attribute_values',
            'pipeline',
            'stage',
        ])->scopeQuery(function ($query) use ($pipelineId, $pipelineStageId, $term, $createdAtRange) {
            return $query->select(
                'leads.id as id',
                'leads.created_at as created_at',
                'title',
                'lead_value',
                'persons.name as person_name',
                'leads.person_id as person_id',
                'lead_pipelines.id as lead_pipeline_id',
                'lead_pipeline_stages.name as status',
                'lead_pipeline_stages.id as lead_pipeline_stage_id'
            )
                ->addSelect(DB::raw('DATEDIFF('.DB::getTablePrefix().'leads.created_at + INTERVAL lead_pipelines.rotten_days DAY, now()) as rotten_days'))
                ->leftJoin('persons', 'leads.person_id', '=', 'persons.id')
                ->leftJoin('lead_pipelines', 'leads.lead_pipeline_id', '=', 'lead_pipelines.id')
                ->leftJoin('lead_pipeline_stages', 'leads.lead_pipeline_stage_id', '=', 'lead_pipeline_stages.id')
                ->where('title', 'like', "%$term%")
                ->where('leads.lead_pipeline_id', $pipelineId)
                ->where('leads.lead_pipeline_stage_id', $pipelineStageId)
                ->when($createdAtRange, function ($query) use ($createdAtRange) {
                    return $query->whereBetween('leads.created_at', $createdAtRange);
                })
                ->where(function ($query) {
                    if ($userIds = bouncer()->getAuthorizedUserIds()) {
                        $query->whereIn('leads.user_id', $userIds);
                    }
                });
        });
    }

    /**
     * Fields on the linked Person that the Lead form lets you edit even when the Person
     * already exists — e.g. a contact auto-created from an inbound WhatsApp message with no
     * company or ID number on file yet (see docs/whatsapp-addon.md, lead capture). Email,
     * phone and name are deliberately excluded: they double as the WhatsApp routing identity
     * for every lead/conversation that Person has, not just the one being edited here, so
     * changing them stays a deliberate action in Contacts > Personas.
     *
     * `organization_name` is how the form hands over a company typed as
     * "Agregar como nuevo" (the lookup has no id for it yet);
     * PersonRepository::update() turns it into an `organization_id`.
     */
    private const PERSON_FIELDS_EDITABLE_FROM_LEAD = ['organization_id', 'organization_name', 'numero_documento'];

    /**
     * Persist changes to the small subset of an existing Person's fields the Lead form allows
     * editing directly (see PERSON_FIELDS_EDITABLE_FROM_LEAD).
     *
     * PersonRepository::update() recomputes `user_id`/`unique_id` from whatever keys are
     * present in the payload, so handing it just these fields would null out the person's
     * owner and corrupt the dedupe key. Merging them onto the person's current full
     * representation first keeps this equivalent to a normal full-form save from
     * Contacts > Personas, which already submits every field.
     *
     * @return Person
     */
    private function syncPersonFieldsEditableFromLead(Person $person, array $personData)
    {
        $editableFields = array_intersect_key($personData, array_flip(self::PERSON_FIELDS_EDITABLE_FROM_LEAD));

        /**
         * The form always posts these fields, so drop the ones that carry the
         * value the Person already has: a Lead saved without touching the
         * contact should not rewrite (nor activity-log) the Person. A typed
         * organization name is always a change — it has no id to compare yet.
         */
        $editableFields = array_filter($editableFields, function ($value, $code) use ($person) {
            if ($code === 'organization_name') {
                return filled($value);
            }

            return (string) ($value ?? '') !== (string) ($person->{$code} ?? '');
        }, ARRAY_FILTER_USE_BOTH);

        if (empty($editableFields)) {
            return $person;
        }

        /**
         * A Person with no emails/contact_numbers on file casts those columns to `null`
         * (Eloquent's array cast doesn't coerce null to `[]`), and the phone/email attribute
         * savers below iterate that value directly — pass `[]` instead of letting a genuinely
         * empty contact drop into a "foreach on null" error.
         */
        $currentPersonData = array_merge($person->toArray(), [
            'entity_type' => 'persons',
            'emails' => $person->emails ?? [],
            'contact_numbers' => $person->contact_numbers ?? [],
        ]);

        return $this->personRepository->update(
            array_merge($currentPersonData, $editableFields),
            $person->id
        );
    }

    /**
     * Create.
     *
     * @return Lead
     */
    public function create(array $data)
    {
        /**
         * If a person is provided, create or update the person and set the `person_id`.
         */
        if (isset($data['person'])) {
            if (! empty($data['person']['id'])) {
                $person = $this->personRepository->findOrFail($data['person']['id']);

                $person = $this->syncPersonFieldsEditableFromLead($person, $data['person']);
            } else {
                /**
                 * Assign the person to the lead owner (falling back to the current user) so that the
                 * person is not created with a null `user_id`, which would otherwise hide it from the
                 * person listing for users restricted to group/individual data scope.
                 */
                $person = $this->personRepository->create(array_merge($data['person'], [
                    'entity_type' => 'persons',
                    'user_id' => $data['user_id'] ?? auth()->guard('user')->id(),
                ]));
            }

            $data['person_id'] = $person->id;
        }

        if (empty($data['expected_close_date'])) {
            $data['expected_close_date'] = null;
        }

        $lead = parent::create(array_merge([
            'lead_pipeline_id' => 1,
            'lead_pipeline_stage_id' => 1,
        ], $data));

        $this->attributeValueRepository->save(array_merge($data, [
            'entity_id' => $lead->id,
        ]));

        if (isset($data['products'])) {
            foreach ($data['products'] as $product) {
                $this->productRepository->create(array_merge($product, [
                    'lead_id' => $lead->id,
                    'amount' => $product['price'] * $product['quantity'],
                ]));
            }
        }

        return $lead;
    }

    /**
     * Update.
     *
     * @param  int  $id
     * @param  array|Collection  $attributes
     * @return Lead
     */
    public function update(array $data, $id, $attributes = [])
    {
        /**
         * If a person is provided, create or update the person and set the `person_id`.
         * Be cautious, as a lead can be updated without providing person data.
         * For example, in the lead Kanban section, when switching stages, only the stage will be updated.
         */
        if (isset($data['person'])) {
            if (! empty($data['person']['id'])) {
                $person = $this->personRepository->findOrFail($data['person']['id']);

                $person = $this->syncPersonFieldsEditableFromLead($person, $data['person']);
            } else {
                /**
                 * Assign the person to the lead owner (falling back to the current user) so that the
                 * person is not created with a null `user_id`, which would otherwise hide it from the
                 * person listing for users restricted to group/individual data scope.
                 */
                $person = $this->personRepository->create(array_merge($data['person'], [
                    'entity_type' => 'persons',
                    'user_id' => $data['user_id'] ?? auth()->guard('user')->id(),
                ]));
            }

            $data['person_id'] = $person->id;
        }

        if (isset($data['lead_pipeline_stage_id'])) {
            $stage = $this->stageRepository->find($data['lead_pipeline_stage_id']);

            if (in_array($stage->code, ['won', 'lost'])) {
                $data['closed_at'] = $data['closed_at'] ?? Carbon::now();
            } else {
                $data['closed_at'] = null;
            }
        }

        if (empty($data['expected_close_date'])) {
            $data['expected_close_date'] = null;
        }

        $lead = parent::update($data, $id);

        /**
         * If attributes are provided, only save the provided attributes and return.
         * A collection of attributes may also be provided, which will be treated as valid,
         * regardless of whether it is empty or not.
         */
        if (! empty($attributes)) {
            /**
             * If attributes are provided as an array, then fetch the attributes from the database;
             * otherwise, use the provided collection of attributes.
             */
            if (is_array($attributes)) {
                $conditions = ['entity_type' => $data['entity_type']];

                if (isset($data['quick_add'])) {
                    $conditions['quick_add'] = 1;
                }

                $attributes = $this->attributeRepository->where($conditions)
                    ->whereIn('code', $attributes)
                    ->get();
            }

            $this->attributeValueRepository->save(array_merge($data, [
                'entity_id' => $lead->id,
            ]), $attributes);

            return $lead;
        }

        $this->attributeValueRepository->save(array_merge($data, [
            'entity_id' => $lead->id,
        ]));

        $previousProductIds = $lead->products()->pluck('id');

        if (isset($data['products'])) {
            foreach ($data['products'] as $productId => $productInputs) {
                if (Str::contains($productId, 'product_')) {
                    $this->productRepository->create(array_merge([
                        'lead_id' => $lead->id,
                    ], $productInputs));
                } else {
                    if (is_numeric($index = $previousProductIds->search($productId))) {
                        $previousProductIds->forget($index);
                    }

                    $this->productRepository->update($productInputs, $productId);
                }
            }
        }

        foreach ($previousProductIds as $productId) {
            $this->productRepository->delete($productId);
        }

        return $lead;
    }
}
