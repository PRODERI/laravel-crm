{!! view_render_event('admin.dashboard.index.top_sales_persons_revenue.before') !!}

<!-- Ventas por Vendedor (Monto) -->
<v-dashboard-top-sales-persons-revenue>
    <!-- Shimmer -->
    <x-admin::shimmer.dashboard.index.top-sales-persons />
</v-dashboard-top-sales-persons-revenue>

{!! view_render_event('admin.dashboard.index.top_sales_persons_revenue.after') !!}

@pushOnce('scripts')
    <script
        type="text/x-template"
        id="v-dashboard-top-sales-persons-revenue-template"
    >
        <!-- Shimmer -->
        <template v-if="isLoading">
            <x-admin::shimmer.dashboard.index.top-sales-persons />
        </template>

        <template v-else>
            <div class="w-full self-start rounded-lg border border-gray-300 bg-white dark:border-gray-800 dark:bg-gray-900">
                <div class="flex items-center justify-between p-4">
                    <p class="text-base font-semibold text-gray-600 dark:text-gray-300">
                        @lang('admin::app.dashboard.index.top-sales-persons.revenue-title')
                    </p>
                </div>

                <div
                    class="flex flex-col gap-4 px-4 pb-4"
                    v-if="report.statistics.length"
                >
                    <!-- Bar Chart -->
                    <x-admin::charts.bar
                        ::labels="chartLabels"
                        ::datasets="chartDatasets"
                        ::formatted-values="formattedValues"
                        ::aspect-ratio="chartAspectRatio"
                        index-axis="y"
                    />

                    <!-- Detalle por vendedor -->
                    <div class="flex flex-col">
                        <div
                            class="flex items-center justify-between gap-2.5 border-b py-2.5 last:border-b-0 dark:border-gray-800"
                            v-for="item in report.statistics"
                        >
                            <p
                                class="text-gray-600 dark:text-gray-300"
                                v-text="item.name"
                            >
                            </p>

                            <p class="whitespace-nowrap font-medium text-gray-800 dark:text-white">
                                @{{ item.formatted_revenue }}
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Sin ventas en el rango -->
                <div
                    class="flex flex-col gap-8 p-4"
                    v-else
                >
                    <div class="grid justify-center justify-items-center gap-3.5 py-2.5">
                        <img
                            src="{{ vite()->asset('images/empty-placeholders/default.svg') }}"
                            class="dark:mix-blend-exclusion dark:invert"
                        >

                        <div class="flex flex-col items-center">
                            <p class="text-base font-semibold text-gray-400">
                                @lang('admin::app.dashboard.index.top-sales-persons.empty-title')
                            </p>

                            <p class="text-gray-400">
                                @lang('admin::app.dashboard.index.top-sales-persons.empty-info')
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </template>
    </script>

    <script type="module">
        app.component('v-dashboard-top-sales-persons-revenue', {
            template: '#v-dashboard-top-sales-persons-revenue-template',

            data() {
                return {
                    report: [],

                    isLoading: true,
                }
            },

            computed: {
                chartLabels() {
                    return this.report.statistics.map(({ name }) => name);
                },

                chartDatasets() {
                    return [{
                        data: this.report.statistics.map(({ revenue }) => revenue),
                        backgroundColor: '#8979FF',
                        borderRadius: 4,
                    }];
                },

                formattedValues() {
                    return this.report.statistics.map(({ formatted_revenue }) => formatted_revenue);
                },

                /**
                 * Las barras son horizontales: cuantos mas vendedores, mas
                 * alto tiene que ser el lienzo para que no se aplasten.
                 */
                chartAspectRatio() {
                    const count = this.report.statistics.length || 1;

                    return Math.max(1, 7 / count);
                },
            },

            mounted() {
                this.getStats({});

                this.$emitter.on('reporting-filter-updated', this.getStats);
            },

            methods: {
                getStats(filters) {
                    this.isLoading = true;

                    var filters = Object.assign({}, filters);

                    filters.type = 'top-sales-persons-revenue';

                    this.$axios.get("{{ route('admin.dashboard.stats') }}", {
                            params: filters
                        })
                        .then(response => {
                            this.report = response.data;

                            this.isLoading = false;
                        })
                        .catch(error => {});
                }
            }
        });
    </script>
@endPushOnce
