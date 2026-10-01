<?php

namespace Webkul\Admin\DataGrids\Lead;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Webkul\Attribute\Models\Attribute;
use Webkul\Attribute\Models\AttributeValue;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\Contract\Repositories\Pipeline;
use Webkul\DataGrid\DataGrid;
use Webkul\Lead\Repositories\PipelineRepository;
use Webkul\Lead\Repositories\SourceRepository;
use Webkul\Lead\Repositories\StageRepository;
use Webkul\Lead\Repositories\TypeRepository;
use Webkul\Tag\Repositories\TagRepository;
use Webkul\User\Repositories\UserRepository;

class LeadDataGrid extends DataGrid
{
    /**
     * Pipeline instance.
     *
     * @var Pipeline
     */
    protected $pipeline;

    /**
     * Create data grid instance.
     *
     * @return void
     */
    public function __construct(
        protected PipelineRepository $pipelineRepository,
        protected StageRepository $stageRepository,
        protected SourceRepository $sourceRepository,
        protected TypeRepository $typeRepository,
        protected UserRepository $userRepository,
        protected TagRepository $tagRepository,
    ) {
        if (request('pipeline_id')) {
            $this->pipeline = $this->pipelineRepository->find(request('pipeline_id'));
        } else {
            $this->pipeline = $this->pipelineRepository->getDefaultPipeline();
        }
    }

    /**
     * Prepare query builder.
     */
    public function prepareQueryBuilder(): Builder
    {
        $tablePrefix = DB::getTablePrefix();

        $queryBuilder = DB::table('leads')
            ->addSelect(
                'leads.id',
                'leads.title',
                'leads.status',
                'leads.lead_value',
                'leads.expected_close_date',
                'lead_sources.name as lead_source_name',
                'lead_types.name as lead_type_name',
                'leads.created_at',
                'lead_pipeline_stages.name as stage',
                'lead_tags.tag_id as tag_id',
                'users.id as user_id',
                'users.name as sales_person',
                'persons.id as person_id',
                'persons.name as person_name',
                'tags.name as tag_name',
                'lead_pipelines.rotten_days as pipeline_rotten_days',
                'lead_pipeline_stages.code as stage_code',
                'fecha_venta_values.date_value as fecha_venta',
                DB::raw('CASE WHEN DATEDIFF(NOW(),'.$tablePrefix.'leads.created_at) >='.$tablePrefix.'lead_pipelines.rotten_days THEN 1 ELSE 0 END as rotten_lead'),
            )
            ->leftJoin('users', 'leads.user_id', '=', 'users.id')
            ->leftJoin('persons', 'leads.person_id', '=', 'persons.id')
            ->leftJoin('lead_types', 'leads.lead_type_id', '=', 'lead_types.id')
            ->leftJoin('lead_pipeline_stages', 'leads.lead_pipeline_stage_id', '=', 'lead_pipeline_stages.id')
            ->leftJoin('lead_sources', 'leads.lead_source_id', '=', 'lead_sources.id')
            ->leftJoin('lead_pipelines', 'leads.lead_pipeline_id', '=', 'lead_pipelines.id')
            ->leftJoin('lead_tags', 'leads.id', '=', 'lead_tags.lead_id')
            ->leftJoin('tags', 'tags.id', '=', 'lead_tags.tag_id')
            /**
             * `fecha_venta` es un atributo personalizado (EAV en attribute_values,
             * no una columna de leads) migrado de Bitrix24 — ver
             * App\Console\Commands\InstallSalesAttributes. Se joinea acá para
             * poder filtrar/ordenar por él igual que por created_at o
             * expected_close_date, que sí son columnas nativas.
             *
             * El join filtra por `attribute_id` (resuelto una sola vez abajo),
             * no solo por entity_id/entity_type: cada lead tiene una fila en
             * attribute_values POR CADA atributo personalizado (10 en este
             * proyecto), así que unir solo por entity_id multiplica cada lead
             * por ~10 filas. La unicidad real es (entity_type, entity_id,
             * attribute_id) — fijar también attribute_id es lo que garantiza
             * como mucho una fila por lead.
             */
            ->leftJoin('attribute_values as fecha_venta_values', function ($join) {
                $fechaVentaAttributeId = Attribute::where('code', 'fecha_venta')
                    ->where('entity_type', 'leads')
                    ->value('id');

                $join->on('fecha_venta_values.entity_id', '=', 'leads.id')
                    ->where('fecha_venta_values.entity_type', '=', 'leads')
                    ->where('fecha_venta_values.attribute_id', '=', $fechaVentaAttributeId);
            })
            ->groupBy('leads.id')
            ->where('leads.lead_pipeline_id', $this->pipeline->id);

        /**
         * Custom (user defined) attribute values live in the EAV `attribute_values` table, so they
         * are pulled in as correlated sub-selects only when exporting. They are hidden from the
         * grid display (see prepareColumns) but included in the exported file.
         */
        if (request()->boolean('export')) {
            $queryBuilder->addSelect('persons.emails', 'persons.contact_numbers');

            /**
             * Empresa y cédula viven en la Person, no en el Lead. La empresa es
             * una FK a organizations; `numero_documento` es un atributo EAV de
             * persons (crm:install-contact-attributes). Subselects para no
             * multiplicar filas ni tocar el groupBy.
             */
            $queryBuilder->addSelect(
                DB::raw(
                    '(SELECT '.$tablePrefix.'organizations.name FROM '.$tablePrefix.'organizations'.
                    ' WHERE '.$tablePrefix.'organizations.id = '.$tablePrefix.'persons.organization_id) as organization_name'
                ),
            );

            $documentoAttributeId = Attribute::where('code', 'numero_documento')
                ->where('entity_type', 'persons')
                ->value('id');

            $queryBuilder->addSelect(
                $documentoAttributeId
                    ? DB::raw(
                        '(SELECT '.$tablePrefix.'attribute_values.text_value FROM '.$tablePrefix.'attribute_values'.
                        ' WHERE '.$tablePrefix.'attribute_values.entity_id = '.$tablePrefix.'leads.person_id'.
                        ' AND '.$tablePrefix.'attribute_values.attribute_id = '.(int) $documentoAttributeId.
                        ' AND '.$tablePrefix."attribute_values.entity_type = 'persons' LIMIT 1) as numero_documento"
                    )
                    : DB::raw('NULL as numero_documento')
            );

            /**
             * Un lead puede tener varios productos: se concatenan en el mismo
             * orden (por lead_products.id) para que producto[n] ↔ cantidad[n].
             * Subselects correlacionados, así no se multiplican filas ni
             * interfiere con el groupBy('leads.id').
             */
            $queryBuilder->addSelect(
                DB::raw(
                    '(SELECT GROUP_CONCAT('.$tablePrefix.'products.name ORDER BY '.$tablePrefix."lead_products.id SEPARATOR ' | ')".
                    ' FROM '.$tablePrefix.'lead_products'.
                    ' JOIN '.$tablePrefix.'products ON '.$tablePrefix.'products.id = '.$tablePrefix.'lead_products.product_id'.
                    ' WHERE '.$tablePrefix.'lead_products.lead_id = '.$tablePrefix.'leads.id) as producto'
                ),
                DB::raw(
                    '(SELECT GROUP_CONCAT('.$tablePrefix.'lead_products.quantity ORDER BY '.$tablePrefix."lead_products.id SEPARATOR ' | ')".
                    ' FROM '.$tablePrefix.'lead_products'.
                    ' WHERE '.$tablePrefix.'lead_products.lead_id = '.$tablePrefix.'leads.id) as cantidad'
                ),
            );

            foreach ($this->getCustomAttributes() as $attribute) {
                $valueColumn = AttributeValue::$attributeTypeFields[$attribute->type] ?? 'text_value';

                /**
                 * Boolean fields (e.g. `retencion`) store 1/0, and `select`
                 * fields (e.g. `tipo_afiliado`) store the option *id* in
                 * `integer_value` — neither means anything in a spreadsheet.
                 * These only reshape what the export SELECT returns;
                 * attribute_values/attribute_options are never touched.
                 */
                $optionsJoin = '';

                if ($attribute->type === 'boolean') {
                    $selectedValue = "CASE {$tablePrefix}attribute_values.{$valueColumn} WHEN 1 THEN 'Sí' WHEN 0 THEN 'No' ELSE NULL END";
                } elseif ($attribute->type === 'select') {
                    $selectedValue = $tablePrefix.'attribute_options.name';
                    $optionsJoin = ' LEFT JOIN '.$tablePrefix.'attribute_options ON '.$tablePrefix.'attribute_options.id = '.$tablePrefix.'attribute_values.'.$valueColumn;
                } else {
                    $selectedValue = $tablePrefix.'attribute_values.'.$valueColumn;
                }

                $queryBuilder->addSelect(DB::raw(
                    '(SELECT '.$selectedValue.
                    ' FROM '.$tablePrefix.'attribute_values'.
                    $optionsJoin.
                    ' WHERE '.$tablePrefix.'attribute_values.entity_id = '.$tablePrefix.'leads.id'.
                    ' AND '.$tablePrefix.'attribute_values.attribute_id = '.(int) $attribute->id.
                    ' AND '.$tablePrefix."attribute_values.entity_type = 'leads'".
                    ' LIMIT 1) as '.$attribute->code
                ));
            }
        }

        if ($userIds = bouncer()->getAuthorizedUserIds()) {
            $queryBuilder->whereIn('leads.user_id', $userIds);
        }

        if (! is_null(request()->input('rotten_lead.in'))) {
            $queryBuilder->havingRaw($tablePrefix.'rotten_lead = ?', [
                (int) request()->input('rotten_lead.in'),
            ]);
        }

        $this->addFilter('id', 'leads.id');
        $this->addFilter('user', 'leads.user_id');
        $this->addFilter('sales_person', 'users.name');
        $this->addFilter('lead_source_name', 'lead_sources.id');
        $this->addFilter('lead_type_name', 'lead_types.id');
        $this->addFilter('person_name', 'persons.name');
        $this->addFilter('type', 'lead_pipeline_stages.code');
        $this->addFilter('stage', 'lead_pipeline_stages.id');
        $this->addFilter('tag_name', 'tags.name');
        $this->addFilter('expected_close_date', 'leads.expected_close_date');
        $this->addFilter('created_at', 'leads.created_at');
        $this->addFilter('fecha_venta', 'fecha_venta_values.date_value');
        $this->addFilter('rotten_lead', DB::raw('DATEDIFF(NOW(), '.$tablePrefix.'leads.created_at) >= '.$tablePrefix.'lead_pipelines.rotten_days'));

        return $queryBuilder;
    }

    /**
     * Prepare columns.
     */
    public function prepareColumns(): void
    {
        $this->addColumn([
            'index' => 'id',
            'label' => trans('admin::app.leads.index.datagrid.id'),
            'type' => 'integer',
            'sortable' => true,
            'filterable' => true,
        ]);

        $this->addColumn([
            'index' => 'sales_person',
            'label' => trans('admin::app.leads.index.datagrid.sales-person'),
            'type' => 'string',
            'searchable' => false,
            'sortable' => true,
            'filterable' => true,
            'filterable_type' => 'searchable_dropdown',
            'filterable_options' => [
                'repository' => UserRepository::class,
                'column' => [
                    'label' => 'name',
                    'value' => 'name',
                ],
            ],
        ]);

        $this->addColumn([
            'index' => 'title',
            'label' => trans('admin::app.leads.index.datagrid.subject'),
            'type' => 'string',
            'searchable' => true,
            'sortable' => true,
        ]);

        $this->addColumn([
            'index' => 'lead_source_name',
            'label' => trans('admin::app.leads.index.datagrid.source'),
            'type' => 'string',
            'searchable' => false,
            'sortable' => true,
            'filterable' => true,
            'filterable_type' => 'dropdown',
            'filterable_options' => $this->sourceRepository->all(['name as label', 'id as value'])->toArray(),
        ]);

        $this->addColumn([
            'index' => 'lead_value',
            'label' => trans('admin::app.leads.index.datagrid.lead-value'),
            'type' => 'string',
            'sortable' => true,
            'searchable' => false,
            'filterable' => true,
            'closure' => fn ($row) => core()->formatBasePrice($row->lead_value, 2),
        ]);

        $this->addColumn([
            'index' => 'lead_type_name',
            'label' => trans('admin::app.leads.index.datagrid.lead-type'),
            'type' => 'string',
            'searchable' => false,
            'sortable' => true,
            'filterable' => true,
            'filterable_type' => 'dropdown',
            'filterable_options' => $this->typeRepository->all(['name as label', 'id as value'])->toArray(),
        ]);

        $this->addColumn([
            'index' => 'tag_name',
            'label' => trans('admin::app.leads.index.datagrid.tag-name'),
            'type' => 'string',
            'searchable' => false,
            'sortable' => true,
            'filterable' => true,
            'filterable_type' => 'searchable_dropdown',
            'closure' => fn ($row) => $row->tag_name ?? '--',
            'filterable_options' => [
                'repository' => TagRepository::class,
                'column' => [
                    'label' => 'name',
                    'value' => 'name',
                ],
            ],
        ]);

        $this->addColumn([
            'index' => 'person_name',
            'label' => trans('admin::app.leads.index.datagrid.contact-person'),
            'type' => 'string',
            'searchable' => false,
            'sortable' => true,
            'filterable' => true,
            'filterable_type' => 'searchable_dropdown',
            'filterable_options' => [
                'repository' => PersonRepository::class,
                'column' => [
                    'label' => 'name',
                    'value' => 'name',
                ],
            ],
            'closure' => function ($row) {
                if (! $row->person_id) {
                    return '--';
                }

                $route = route('admin.contacts.persons.view', $row->person_id);

                return "<a class=\"text-brandColor transition-all hover:underline\" href='".$route."'>".$row->person_name.'</a>';
            },
        ]);

        $this->addColumn([
            'index' => 'stage',
            'label' => trans('admin::app.leads.index.datagrid.stage'),
            'type' => 'string',
            'searchable' => false,
            'sortable' => true,
            'filterable' => true,
            'filterable_type' => 'dropdown',
            'filterable_options' => $this->pipeline->stages->pluck('name', 'id')
                ->map(function ($name, $id) {
                    return ['value' => $id, 'label' => $name];
                })
                ->values()
                ->all(),
        ]);

        $this->addColumn([
            'index' => 'rotten_lead',
            'label' => trans('admin::app.leads.index.datagrid.rotten-lead'),
            'type' => 'string',
            'sortable' => true,
            'searchable' => false,
            'closure' => function ($row) {
                if (! $row->rotten_lead) {
                    return trans('admin::app.leads.index.datagrid.no');
                }

                if (in_array($row->stage_code, ['won', 'lost'])) {
                    return trans('admin::app.leads.index.datagrid.no');
                }

                return trans('admin::app.leads.index.datagrid.yes');
            },
        ]);

        $this->addColumn([
            'index' => 'expected_close_date',
            'label' => trans('admin::app.leads.index.datagrid.date-to'),
            'type' => 'date',
            'searchable' => false,
            'sortable' => true,
            'filterable' => true,
            'filterable_type' => 'date_range',
            'closure' => function ($row) {
                if (! $row->expected_close_date) {
                    return '--';
                }

                return $row->expected_close_date;
            },
        ]);

        $this->addColumn([
            'index' => 'created_at',
            'label' => trans('admin::app.leads.index.datagrid.created-at'),
            'type' => 'date',
            'searchable' => false,
            'sortable' => true,
            'filterable' => true,
            'filterable_type' => 'date_range',
        ]);

        $this->addColumn([
            'index' => 'fecha_venta',
            'label' => trans('admin::app.leads.index.datagrid.fecha-venta'),
            'type' => 'date',
            'searchable' => false,
            'sortable' => true,
            'filterable' => true,
            'filterable_type' => 'date_range',
            'closure' => function ($row) {
                return $row->fecha_venta ?: '--';
            },
        ]);

        /**
         * User defined attributes are hidden from the grid but included in the export so the data
         * entered into custom fields can be exported alongside the built-in columns.
         */
        if (request()->boolean('export')) {
            $this->addColumn([
                'index' => 'emails',
                'label' => trans('admin::app.leads.index.datagrid.email'),
                'type' => 'string',
                'searchable' => false,
                'sortable' => false,
                'filterable' => false,
                'visibility' => false,
            ]);

            foreach ([
                'contact_numbers' => 'Teléfono',
                'numero_documento' => 'Cédula / Documento',
                'organization_name' => 'Empresa',
                'producto' => 'Producto',
                'cantidad' => 'Cantidad',
            ] as $index => $label) {
                $this->addColumn([
                    'index' => $index,
                    'label' => $label,
                    'type' => 'string',
                    'searchable' => false,
                    'sortable' => false,
                    'filterable' => false,
                    'visibility' => false,
                ]);
            }

            foreach ($this->getCustomAttributes() as $attribute) {
                $this->addColumn([
                    'index' => $attribute->code,
                    'label' => $attribute->name,
                    'type' => 'string',
                    'searchable' => false,
                    'sortable' => false,
                    'filterable' => false,
                    'visibility' => false,
                ]);
            }
        }
    }

    /**
     * Retrieve the user defined attributes for leads.
     */
    protected function getCustomAttributes(): Collection
    {
        static $attributes;

        return $attributes ??= Attribute::query()
            ->where('entity_type', 'leads')
            ->where('is_user_defined', 1)
            ->get();
    }

    /**
     * Prepare actions.
     */
    public function prepareActions(): void
    {
        if (bouncer()->hasPermission('leads.view')) {
            $this->addAction([
                'icon' => 'icon-eye',
                'title' => trans('admin::app.leads.index.datagrid.view'),
                'method' => 'GET',
                'url' => fn ($row) => route('admin.leads.view', $row->id),
            ]);
        }

        if (bouncer()->hasPermission('leads.delete')) {
            $this->addAction([
                'icon' => 'icon-delete',
                'title' => trans('admin::app.leads.index.datagrid.delete'),
                'method' => 'delete',
                'url' => fn ($row) => route('admin.leads.delete', $row->id),
            ]);
        }
    }

    /**
     * Prepare mass actions.
     */
    public function prepareMassActions(): void
    {
        $this->addMassAction([
            'icon' => 'icon-delete',
            'title' => trans('admin::app.leads.index.datagrid.mass-delete'),
            'method' => 'POST',
            'url' => route('admin.leads.mass_delete'),
        ]);

        $this->addMassAction([
            'title' => trans('admin::app.leads.index.datagrid.mass-update'),
            'url' => route('admin.leads.mass_update'),
            'method' => 'POST',
            'options' => $this->pipeline->stages->map(fn ($stage) => [
                'label' => $stage->name,
                'value' => $stage->id,
            ])->toArray(),
        ]);
    }
}
