<div class="grid w-full gap-4 self-start rounded-lg border border-gray-300 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
    <div class="shimmer h-[17px] w-48"></div>

    <!-- Barras horizontales -->
    <div class="grid gap-3">
        @foreach (range(1, 4) as $i)
            <div class="flex items-center gap-2.5">
                <div class="shimmer h-[15px] w-[84px] shrink-0"></div>

                <div
                    class="shimmer h-[24px]"
                    style="width: {{ rand(30, 100) }}%"
                ></div>
            </div>
        @endforeach
    </div>

    <!-- Detalle -->
    <div class="grid gap-2.5">
        @foreach (range(1, 3) as $i)
            <div class="flex items-center justify-between gap-2.5">
                <div class="shimmer h-[17px] w-[140px]"></div>

                <div class="shimmer h-[17px] w-[90px]"></div>
            </div>
        @endforeach
    </div>
</div>
