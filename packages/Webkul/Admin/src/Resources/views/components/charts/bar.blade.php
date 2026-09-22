<v-charts-bar {{ $attributes }}></v-charts-bar>

@pushOnce('scripts')
    <!-- SEO Vue Component Template -->
    <script
        type="text/x-template"
        id="v-charts-bar-template"
    >
        <canvas
            :id="$.uid + '_chart'"
            class="flex w-full max-w-full items-end"
            :style="'aspect-ratio:' + aspectRatio + '/1'"
            style=""
        ></canvas>
    </script>

    <script type="module">
        app.component('v-charts-bar', {
            template: '#v-charts-bar-template',

            props: {
                labels: {
                    type: Array,
                    default: [],
                },

                datasets: {
                    type: Array,
                    default: [],
                },

                aspectRatio: {
                    type: Number,
                    default: 3.23,
                },

                /**
                 * 'y' dibuja las barras en horizontal — util cuando las
                 * etiquetas son nombres largos y no numeros o fechas.
                 */
                indexAxis: {
                    type: String,
                    default: 'x',
                },

                /**
                 * Valores ya formateados (moneda, unidades...) alineados con
                 * `labels`, para el tooltip. Vacio = tooltip por defecto de
                 * Chart.js, que es lo que usan el resto de graficos.
                 */
                formattedValues: {
                    type: Array,
                    default: () => [],
                },
            },

            data() {
                return {
                    chart: undefined,
                }
            },

            mounted() {
                this.prepare();
            },

            methods: {
                prepare() {
                    const barCount = this.datasets.length;
                    
                    this.datasets.forEach((dataset) => {
                        dataset.barThickness = Math.max(4, 36 / barCount);
                    });
        
                    if (this.chart) {
                        this.chart.destroy();
                    }

                    const plugins = {
                        legend: {
                            display: false
                        },
                    };

                    if (this.formattedValues.length) {
                        plugins.tooltip = {
                            callbacks: {
                                label: (context) => this.formattedValues[context.dataIndex] ?? context.formattedValue,
                            },
                        };
                    }

                    this.chart = new Chart(document.getElementById(this.$.uid + '_chart'), {
                        type: 'bar',
                        
                        data: {
                            labels: this.labels,

                            datasets: this.datasets,
                        },

                        options: {
                            aspectRatio: this.aspectRatio,

                            indexAxis: this.indexAxis,
                            
                            plugins,
                            
                            scales: {
                                x: {
                                    beginAtZero: true,

                                    border: {
                                        dash: [8, 4],
                                    }
                                },

                                y: {
                                    beginAtZero: true,
                                    border: {
                                        dash: [8, 4],
                                    }
                                }
                            }
                        }
                    });
                }
            }
        });
    </script>
@endPushOnce