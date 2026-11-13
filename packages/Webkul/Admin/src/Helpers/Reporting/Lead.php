<?php

namespace Webkul\Admin\Helpers\Reporting;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Webkul\Attribute\Models\Attribute;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\Lead\Repositories\PipelineRepository;
use Webkul\Lead\Repositories\StageRepository;

class Lead extends AbstractReporting
{
    /**
     * The channel ids.
     */
    protected array $stageIds;

    /**
     * The all stage ids.
     */
    protected array $allStageIds;

    /**
     * The won stage ids.
     */
    protected array $wonStageIds;

    /**
     * The lost stage ids.
     */
    protected array $lostStageIds;

    /**
     * The pipeline the dashboard is scoped to.
     */
    protected $pipeline;

    /**
     * Create a helper instance.
     *
     * @return void
     */
    public function __construct(
        protected LeadRepository $leadRepository,
        protected StageRepository $stageRepository,
        protected PipelineRepository $pipelineRepository
    ) {
        $this->pipeline = request('pipeline_id')
            ? $this->pipelineRepository->find(request('pipeline_id'))
            : null;

        if (! $this->pipeline) {
            $this->pipeline = $this->pipelineRepository->getDefaultPipeline();
        }

        $stages = $this->pipeline->stages;

        $this->allStageIds = $stages->pluck('id')->toArray();

        $this->wonStageIds = $stages->where('code', 'won')->pluck('id')->toArray();

        $this->lostStageIds = $stages->where('code', 'lost')->pluck('id')->toArray();

        parent::__construct();
    }

    /**
     * Lead query limited to what the current user is allowed to see.
     */
    protected function scopedLeads()
    {
        $query = $this->leadRepository->resetModel()->newQuery();

        $userIds = auth()->guard('user')->check() ? bouncer()->getAuthorizedUserIds() : null;

        return is_null($userIds) ? $query : $query->whereIn('leads.user_id', $userIds);
    }

    /**
     * Returns current customers over time
     *
     * @param  string  $period
     */
    public function getTotalLeadsOverTime($period = 'auto'): array
    {
        $this->stageIds = $this->allStageIds;

        $period = $this->determinePeriod($period);

        return $this->getOverTimeStats($this->startDate, $this->endDate, 'leads.id', 'created_at', $period);
    }

    /**
     * Returns current customers over time
     *
     * @param  string  $period
     */
    public function getTotalWonLeadsOverTime($period = 'auto'): array
    {
        $this->stageIds = $this->wonStageIds;

        $period = $this->determinePeriod($period);

        // fecha_venta, no closed_at — ver getTotalWonLeadValue(). Si no,
        // esta línea de tendencia no sumaría lo mismo que el KPI de arriba.
        return $this->getOverTimeStats($this->startDate, $this->endDate, 'leads.id', period: $period, dateIsFechaVenta: true);
    }

    /**
     * Returns current customers over time
     *
     * @param  string  $period
     */
    public function getTotalLostLeadsOverTime($period = 'auto'): array
    {
        $this->stageIds = $this->lostStageIds;

        $period = $this->determinePeriod($period);

        return $this->getOverTimeStats($this->startDate, $this->endDate, 'leads.id', 'closed_at', $period);
    }

    /**
     * Determine the appropriate period based on date range
     *
     * @param  string  $period
     */
    protected function determinePeriod($period = 'auto'): string
    {
        if ($period !== 'auto') {
            return $period;
        }

        $diffInDays = $this->startDate->diffInDays($this->endDate);
        $diffInMonths = $this->startDate->diffInMonths($this->endDate);
        $diffInYears = $this->startDate->diffInYears($this->endDate);

        if ($diffInYears > 3) {
            return 'year';
        } elseif ($diffInMonths > 6) {
            return 'month';
        } elseif ($diffInDays > 60) {
            return 'week';
        } else {
            return 'day';
        }
    }

    /**
     * Retrieves total leads and their progress.
     */
    public function getTotalLeadsProgress(): array
    {
        return [
            'previous' => $previous = $this->getTotalLeads($this->lastStartDate, $this->lastEndDate),
            'current' => $current = $this->getTotalLeads($this->startDate, $this->endDate),
            'progress' => $this->getPercentageChange($previous, $current),
        ];
    }

    /**
     * Retrieves total leads by date
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     */
    public function getTotalLeads($startDate, $endDate): int
    {
        return $this->scopedLeads()
            ->where('lead_pipeline_id', $this->pipeline->id)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->count();
    }

    /**
     * Retrieves average leads per day and their progress.
     */
    public function getAverageLeadsPerDayProgress(): array
    {
        return [
            'previous' => $previous = $this->getAverageLeadsPerDay($this->lastStartDate, $this->lastEndDate),
            'current' => $current = $this->getAverageLeadsPerDay($this->startDate, $this->endDate),
            'progress' => $this->getPercentageChange($previous, $current),
        ];
    }

    /**
     * Retrieves average leads per day
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     */
    public function getAverageLeadsPerDay($startDate, $endDate): float
    {
        $days = $startDate->diffInDays($endDate);

        if ($days == 0) {
            return 0;
        }

        return $this->getTotalLeads($startDate, $endDate) / $days;
    }

    /**
     * Retrieves total lead value and their progress.
     */
    public function getTotalLeadValueProgress(): array
    {
        return [
            'previous' => $previous = $this->getTotalLeadValue($this->lastStartDate, $this->lastEndDate),
            'current' => $current = $this->getTotalLeadValue($this->startDate, $this->endDate),
            'formatted_total' => core()->formatBasePrice($current),
            'progress' => $this->getPercentageChange($previous, $current),
        ];
    }

    /**
     * Retrieves total lead value
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     */
    public function getTotalLeadValue($startDate, $endDate): float
    {
        return $this->scopedLeads()
            ->where('lead_pipeline_id', $this->pipeline->id)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->sum('lead_value');
    }

    /**
     * Retrieves average lead value and their progress.
     */
    public function getAverageLeadValueProgress(): array
    {
        return [
            'previous' => $previous = $this->getAverageLeadValue($this->lastStartDate, $this->lastEndDate),
            'current' => $current = $this->getAverageLeadValue($this->startDate, $this->endDate),
            'formatted_total' => core()->formatBasePrice($current),
            'progress' => $this->getPercentageChange($previous, $current),
        ];
    }

    /**
     * Retrieves average lead value
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     */
    public function getAverageLeadValue($startDate, $endDate): float
    {
        return $this->scopedLeads()
            ->where('lead_pipeline_id', $this->pipeline->id)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->avg('lead_value') ?? 0;
    }

    /**
     * Retrieves total won lead value and their progress.
     */
    public function getTotalWonLeadValueProgress(): array
    {
        return [
            'previous' => $previous = $this->getTotalWonLeadValue($this->lastStartDate, $this->lastEndDate),
            'current' => $current = $this->getTotalWonLeadValue($this->startDate, $this->endDate),
            'formatted_total' => core()->formatBasePrice($current),
            'progress' => $this->getPercentageChange($previous, $current),
        ];
    }

    /**
     * Retrieves average won lead value.
     *
     * Filtra por `fecha_venta` (custom field migrado de Bitrix24: la fecha
     * real de venta/cobro), no por `created_at` — un lead puede haberse
     * creado meses antes de venderse, así que "Ingresos Ganados" del rango
     * seleccionado no reflejaba ventas reales del período. Ver conversación
     * 2026-09-22.
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     * @return array
     */
    public function getTotalWonLeadValue($startDate, $endDate): ?float
    {
        $query = $this->scopedLeads()
            ->whereIn('lead_pipeline_stage_id', $this->wonStageIds);

        $this->joinFechaVenta($query);

        return $query
            ->whereBetween('fecha_venta_values.date_value', [$startDate, $endDate])
            ->sum('lead_value');
    }

    /**
     * Retrieves average lost lead value and their progress.
     */
    public function getTotalLostLeadValueProgress(): array
    {
        return [
            'previous' => $previous = $this->getTotalLostLeadValue($this->lastStartDate, $this->lastEndDate),
            'current' => $current = $this->getTotalLostLeadValue($this->startDate, $this->endDate),
            'formatted_total' => core()->formatBasePrice($current),
            'progress' => $this->getPercentageChange($previous, $current),
        ];
    }

    /**
     * Retrieves average lost lead value
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     * @return array
     */
    public function getTotalLostLeadValue($startDate, $endDate): ?float
    {
        return $this->scopedLeads()
            ->whereIn('lead_pipeline_stage_id', $this->lostStageIds)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->sum('lead_value');
    }

    /**
     * Retrieves total lead value by sources. Filtra por `fecha_venta`, ver
     * `getTotalWonLeadValue()`.
     */
    public function getTotalWonLeadValueBySources()
    {
        $query = $this->scopedLeads()
            ->select(
                'lead_sources.name',
                DB::raw('SUM(lead_value) as total')
            )
            ->leftJoin('lead_sources', 'leads.lead_source_id', '=', 'lead_sources.id')
            ->whereIn('lead_pipeline_stage_id', $this->wonStageIds);

        $this->joinFechaVenta($query);

        return $query
            ->whereBetween('fecha_venta_values.date_value', [$this->startDate, $this->endDate])
            ->groupBy('lead_source_id')
            ->get();
    }

    /**
     * Retrieves total lead value by types. Filtra por `fecha_venta`, ver
     * `getTotalWonLeadValue()`.
     */
    public function getTotalWonLeadValueByTypes()
    {
        $query = $this->scopedLeads()
            ->select(
                'lead_types.name',
                DB::raw('SUM(lead_value) as total')
            )
            ->leftJoin('lead_types', 'leads.lead_type_id', '=', 'lead_types.id')
            ->whereIn('lead_pipeline_stage_id', $this->wonStageIds);

        $this->joinFechaVenta($query);

        return $query
            ->whereBetween('fecha_venta_values.date_value', [$this->startDate, $this->endDate])
            ->groupBy('lead_type_id')
            ->get();
    }

    /**
     * Joinea el atributo personalizado `fecha_venta` (EAV en
     * attribute_values) filtrando también por `attribute_id`, no solo por
     * entity_id/entity_type: cada lead tiene una fila en attribute_values
     * por cada atributo personalizado (10 en este proyecto), así que unir
     * solo por entity_id multiplicaría cada lead por ~10 filas — ese fue un
     * bug real la primera vez que se implementó esto (ver conversación
     * 2026-09-22, mismo problema en LeadDataGrid/LeadController). Left join,
     * no inner: una negociación sin fila para este atributo (raro, pero
     * posible en leads muy viejos) no debe desaparecer de listados que no
     * filtran por fecha.
     */
    private function joinFechaVenta($query): void
    {
        $fechaVentaAttributeId = Attribute::where('code', 'fecha_venta')
            ->where('entity_type', 'leads')
            ->value('id');

        $query->leftJoin('attribute_values as fecha_venta_values', function ($join) use ($fechaVentaAttributeId) {
            $join->on('fecha_venta_values.entity_id', '=', 'leads.id')
                ->where('fecha_venta_values.entity_type', '=', 'leads')
                ->where('fecha_venta_values.attribute_id', '=', $fechaVentaAttributeId);
        });
    }

    /**
     * Ventas por vendedor (el usuario asignado al lead) dentro del rango.
     *
     * Filtra por `fecha_venta` y por las etapas ganadas del pipeline
     * seleccionado, igual que `getTotalWonLeadValue()`, para que este bloque
     * cuadre con el KPI de "Ingresos Ganados" de arriba: un lead ganado sin
     * `fecha_venta` no cuenta en ninguno de los dos.
     *
     * @param  int|null  $limit
     * @param  string  $orderBy  `revenue` (monto vendido) o `total_deals`
     *                           (cantidad de ventas cerradas).
     */
    public function getTopSalesPersons($limit = null, string $orderBy = 'revenue'): Collection
    {
        $tablePrefix = DB::getTablePrefix();

        $query = $this->scopedLeads()
            ->select(
                'leads.user_id',
                // Alias propio: `name` a secas chocaria con los accessors
                // del modelo Lead al leer la fila resultante.
                'users.name as sales_person_name',
                DB::raw('SUM('.$tablePrefix.'leads.lead_value) as revenue'),
                DB::raw('COUNT(DISTINCT '.$tablePrefix.'leads.id) as total_deals')
            )
            ->leftJoin('users', 'leads.user_id', '=', 'users.id')
            ->whereIn('lead_pipeline_stage_id', $this->wonStageIds);

        $this->joinFechaVenta($query);

        $items = $query
            ->whereBetween('fecha_venta_values.date_value', [$this->startDate, $this->endDate])
            ->groupBy('leads.user_id', 'users.name')
            ->orderByDesc($orderBy === 'total_deals' ? 'total_deals' : 'revenue')
            ->limit($limit)
            ->get();

        return $items->map(function ($item) {
            return [
                'id' => $item->user_id,
                'name' => $item->sales_person_name ?: trans('admin::app.dashboard.index.top-sales-persons.unassigned'),
                'revenue' => (float) $item->revenue,
                'formatted_revenue' => core()->formatBasePrice($item->revenue),
                'total_deals' => (int) $item->total_deals,
            ];
        });
    }

    /**
     * Retrieves open leads by states.
     */
    public function getOpenLeadsByStates()
    {
        return $this->scopedLeads()
            ->select(
                'lead_pipeline_stages.name',
                DB::raw('COUNT(lead_value) as total')
            )
            ->leftJoin('lead_pipeline_stages', 'leads.lead_pipeline_stage_id', '=', 'lead_pipeline_stages.id')
            ->whereNotIn('lead_pipeline_stage_id', $this->wonStageIds)
            ->whereNotIn('lead_pipeline_stage_id', $this->lostStageIds)
            ->whereBetween('leads.created_at', [$this->startDate, $this->endDate])
            ->groupBy('lead_pipeline_stage_id')
            ->orderByDesc('total')
            ->get();
    }

    /**
     * Returns over time stats.
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     * @param  string  $valueColumn
     * @param  string  $dateColumn  Ignorado cuando $dateIsFechaVenta es true.
     * @param  string  $period
     * @param  bool  $dateIsFechaVenta  Agrupa/filtra por el atributo
     *                                   personalizado `fecha_venta` en vez
     *                                   de una columna nativa de leads — ver
     *                                   joinFechaVenta().
     */
    public function getOverTimeStats($startDate, $endDate, $valueColumn, $dateColumn = 'created_at', $period = 'auto', bool $dateIsFechaVenta = false): array
    {
        $period = $this->determinePeriod($period);

        $intervals = $this->generateTimeIntervals($startDate, $endDate, $period);

        $qualifiedDateColumn = $dateIsFechaVenta ? 'fecha_venta_values.date_value' : $dateColumn;

        $groupColumn = $this->getGroupColumn($qualifiedDateColumn, $period);

        $query = $this->scopedLeads()
            ->select(
                DB::raw("$groupColumn AS date"),
                // Calificado como leads.id: sin el prefijo queda ambiguo en
                // cuanto se joinea attribute_values, que también tiene su
                // propia columna id.
                DB::raw('COUNT(DISTINCT leads.id) AS count'),
                DB::raw('SUM('.\DB::getTablePrefix()."$valueColumn) AS total")
            )
            ->whereIn('lead_pipeline_stage_id', $this->stageIds);

        if ($dateIsFechaVenta) {
            $this->joinFechaVenta($query);
        }

        $query->whereBetween($qualifiedDateColumn, [$startDate, $endDate])
            ->groupBy(DB::raw($groupColumn))
            ->orderBy(DB::raw($groupColumn));

        $results = $query->get();
        $resultLookup = $results->keyBy('date');

        $stats = [];

        foreach ($intervals as $interval) {
            $result = $resultLookup->get($interval['key']);

            $stats[] = [
                'label' => $interval['label'],
                'count' => $result ? (int) $result->count : 0,
                'total' => $result ? (float) $result->total : 0,
            ];
        }

        return $stats;
    }

    /**
     * Generate time intervals based on period
     */
    protected function generateTimeIntervals(Carbon $startDate, Carbon $endDate, string $period): array
    {
        $intervals = [];
        $current = $startDate->copy();

        while ($current <= $endDate) {
            $interval = [
                'key' => $this->formatDateForGrouping($current, $period),
                'label' => $this->formatDateForLabel($current, $period),
            ];

            $intervals[] = $interval;

            switch ($period) {
                case 'day':
                    $current->addDay();

                    break;
                case 'week':
                    $current->addWeek();

                    break;
                case 'month':
                    $current->addMonth();

                    break;
                case 'year':
                    $current->addYear();

                    break;
            }
        }

        return $intervals;
    }

    /**
     * Get the SQL group column based on period
     */
    protected function getGroupColumn(string $dateColumn, string $period): string
    {
        switch ($period) {
            case 'day':
                return "DATE($dateColumn)";
            case 'week':
                return "DATE_FORMAT($dateColumn, '%Y-%u')";
            case 'month':
                return "DATE_FORMAT($dateColumn, '%Y-%m')";
            case 'year':
                return "YEAR($dateColumn)";
            default:
                return "DATE($dateColumn)";
        }
    }

    /**
     * Format date for grouping key
     */
    protected function formatDateForGrouping(Carbon $date, string $period): string
    {
        switch ($period) {
            case 'day':
                return $date->format('Y-m-d');
            case 'week':
                return $date->format('Y-W');
            case 'month':
                return $date->format('Y-m');
            case 'year':
                return $date->format('Y');
            default:
                return $date->format('Y-m-d');
        }
    }

    /**
     * Format date for display label
     */
    protected function formatDateForLabel(Carbon $date, string $period): string
    {
        switch ($period) {
            case 'day':
                return $date->format('M d');
            case 'week':
                return 'Week '.$date->format('W, Y');
            case 'month':
                return $date->format('M Y');
            case 'year':
                return $date->format('Y');
            default:
                return $date->format('M d');
        }
    }
}
