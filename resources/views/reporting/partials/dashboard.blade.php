@if (! empty($reportingDashboard))
    @php
        $reportingFigures = $reportingDashboard['figures'];
        $reportingPoll = $reportingDashboard['pollSeconds'];
    @endphp
    <section data-reporting-dashboard class="macho-card bg-white p-4 sm:p-5"
        x-data="{
            figures: @js(array_map(fn ($figure) => ['formatted' => $figure['formatted'], 'hint' => $figure['hint']], $reportingFigures)),
            updated: '',
            failed: false,
            stopped: false,
            async refresh() {
                if (document.hidden || this.stopped) return;
                try {
                    const response = await fetch(@js(route('analytics.dashboard')), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                    if (response.redirected || [401, 403, 419].includes(response.status)) {
                        this.stopped = true;
                        throw new Error();
                    }
                    if (! response.ok) throw new Error();
                    const data = await response.json();
                    for (const key of Object.keys(this.figures)) {
                        if (data.figures[key]) {
                            this.figures[key] = { formatted: data.figures[key].formatted, hint: data.figures[key].hint };
                        }
                    }
                    this.updated = data.updated_at;
                    this.failed = false;
                } catch (e) {
                    this.failed = true;
                }
            },
        }"
        x-init="setInterval(() => refresh(), {{ $reportingPoll * 1000 }})">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <h3 class="macho-section-title">Business at a glance</h3>
            <span class="text-xs font-bold text-slate-500" aria-live="polite">
                <span x-show="! failed">Refreshes every {{ $reportingPoll }} seconds<span x-show="updated" x-text="' · updated ' + updated"></span></span>
                <span x-show="failed" style="display: none">Automatic refresh failed. Reload the page to see the latest figures.</span>
            </span>
        </div>
        <div class="flex flex-wrap gap-3">
            @foreach ($reportingFigures as $reportingKey => $reportingFigure)
                @php
                    $reportingTag = $reportingFigure['href'] ? 'a' : 'div';
                    $reportingMoney = str_starts_with($reportingKey, 'revenue_');
                @endphp
                <{{ $reportingTag }} @if ($reportingFigure['href']) href="{{ $reportingFigure['href'] }}" @endif class="macho-kpi block min-w-0 flex-auto border-slate-100 {{ $reportingMoney ? 'basis-56' : 'basis-36' }}" data-reporting-figure="{{ $reportingKey }}">
                    <p class="text-sm font-medium text-slate-500">{{ $reportingFigure['label'] }}</p>
                    <p class="mt-2 break-words text-xl font-black tracking-tight text-slate-950" x-text="figures['{{ $reportingKey }}'].formatted">{{ $reportingFigure['formatted'] }}</p>
                    <p class="mt-3 text-xs font-bold text-cyan-700" x-text="figures['{{ $reportingKey }}'].hint">{{ $reportingFigure['hint'] }}</p>
                </{{ $reportingTag }}>
            @endforeach
        </div>
    </section>
@endif
