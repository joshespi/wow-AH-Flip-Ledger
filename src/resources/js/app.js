// Alpine comes from Livewire (@livewireScripts in the layouts). Importing a second copy
// here would race it and break wire:* binding. Register Alpine components on 'alpine:init'
// instead, which Alpine dispatches before it walks the DOM.

import '@fontsource-variable/inter';
import '@fontsource-variable/jetbrains-mono';

// Resolve colors when Chart.js renders, including after the user changes themes.
const chartPalette = new Map();
const liveCharts = new Set();
document.addEventListener('ledger-theme-change', () => {
    chartPalette.clear();
    liveCharts.forEach((chart) => chart.update());
});
const themeColor = (token) => {
    if (!chartPalette.has(token)) {
        chartPalette.set(token, getComputedStyle(document.documentElement).getPropertyValue(token).trim());
    }
    return chartPalette.get(token);
};
const chartColor = (token) => () => themeColor(token);
const chartGrid = chartColor('--chart-grid');
const chartText = chartColor('--text-secondary');
const saleGreen = chartColor('--success');
const buyBlue = chartColor('--chart-buy');
const GOLD = chartColor('--chart-accent');
const REF_DIM = chartColor('--text-muted');
const DAY_MS = 864e5;
const gold = (copper) => copper / 10000;
const goldLabel = (v) => v.toLocaleString(undefined, { maximumFractionDigits: Math.abs(v) < 10 ? 2 : 0 }) + 'g';
const chartLegend = { position: 'bottom', labels: { color: chartText, usePointStyle: true, boxWidth: 8 } };
const chartBase = { responsive: true, maintainAspectRatio: false, animation: false };
const goldAxis = (extra = {}) => ({ grid: { color: chartGrid }, ticks: { color: chartText, callback: goldLabel }, ...extra });
const goldTip = (c) => `${c.dataset.label}: ${goldLabel(c.parsed.y)}`;
// Chart.js loads on demand, so pages without a chart don't carry it.
const mountChart = async (canvas, config) => {
    const { default: Chart } = await import('chart.js/auto');
    if (!canvas.isConnected) return null;

    const chart = new Chart(canvas, {
        ...config,
        plugins: [{ id: 'ledgerTheme', afterDestroy: (c) => liveCharts.delete(c) }],
    });
    liveCharts.add(chart);
    return chart;
};
const line = (label, color, extra = {}) => ({
    label, data: [], borderColor: color, backgroundColor: color, borderWidth: 2, pointRadius: 0, pointHoverRadius: 4, tension: 0, ...extra,
});

// Options of a chart over RealizedRangesService buckets; `scales` adds axes (or overrides x/y).
const rangeOptions = (scales = {}) => ({
    ...chartBase,
    interaction: { mode: 'index', intersect: false },
    scales: {
        x: { grid: { display: false }, ticks: { color: chartText, maxRotation: 0, autoSkip: true, maxTicksLimit: 12 } },
        y: goldAxis(),
        ...scales,
    },
    plugins: {
        legend: chartLegend,
        tooltip: { callbacks: { label: goldTip } },
    },
});

// An Alpine component for a chart with range buttons (`d.ranges[key]`): `config()` supplies the
// Chart.js config, `fill(chart, range)` loads one range into it, starting at `initial`.
const rangeChart = (d, config, fill, initial = 'month') => { let chart = null; return {
    range: initial,

    async init() {
        chart = await mountChart(this.$refs.canvas, config());
        this.show();
    },

    select(key) {
        this.range = key;
        this.show();
    },

    show() {
        if (!chart) return; // a click before Chart.js has loaded; init() shows the stored range
        fill(chart, d.ranges[this.range]);
        chart.update();
    },

    destroy() {
        chart?.destroy();
    },
}; };

document.addEventListener('alpine:init', () => {
    // Light / system / dark buttons. The theme logic itself (reading the saved choice, setting
    // <html class="dark">, following the OS setting) lives in partials/theme-init.blade.php as
    // window.theme, so it runs before first paint; this only stores the choice.
    window.Alpine.data('themeToggle', () => ({
        pref: window.theme.pref(),

        set(pref) {
            this.pref = pref;

            try {
                localStorage.setItem('theme', pref);
            } catch (e) {}

            window.theme.apply(pref);
        },
    }));

    // Shift-click a checkbox to tick or untick every checkbox between it and the last one
    // clicked. Boxes are marked data-range and bound to the Livewire array property `selected`,
    // which is set in one assignment (per-box change events race the server round trip and
    // can drop the clicked box).
    window.Alpine.data('rangeSelect', () => ({
        last: null,

        pick(event) {
            const boxes = [...this.$root.querySelectorAll('input[data-range]')];
            const index = boxes.indexOf(event.target);

            if (event.shiftKey && this.last !== null && this.last !== index) {
                window.getSelection()?.removeAllRanges();

                const ids = new Set(this.$wire.selected.map(String));

                boxes.slice(Math.min(index, this.last), Math.max(index, this.last) + 1).forEach((box) => {
                    event.target.checked ? ids.add(box.value) : ids.delete(box.value);
                });

                this.$wire.selected = [...ids];
            }

            this.last = index;
        },
    }));

    // Press "/" to jump to the page's search box, unless already typing somewhere.
    document.addEventListener('keydown', (e) => {
        if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
        const t = e.target;
        if (t.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName)) return;
        const box = document.querySelector('input[type="search"]');
        if (box && box.offsetParent !== null) { e.preventDefault(); box.focus(); box.select(); }
    });

    // Click-to-sort for server-rendered tables. Headers call sort(columnIndex, 'num' | 'text');
    // body cells carry data-v with the sort key (money cells render colored markup, so the
    // number lives in the attribute). Reorders the existing <tr>s, so no client-side formatting.
    window.Alpine.data('sortableTable', () => ({
        col: null,
        asc: false,

        sort(index, type) {
            // Same column flips direction; a new column starts descending (ascending for text).
            this.asc = this.col === index ? ! this.asc : type === 'text';
            this.col = index;

            const sign = this.asc ? 1 : -1;
            const keyed = [...this.$refs.body.children].map((row) => {
                const raw = row.children[index]?.dataset.v ?? '';
                return { row, key: raw === '' ? null : (type === 'num' ? Number(raw) : raw.toLowerCase()) };
            });

            // Rows with no value always sink to the bottom, whichever way it sorts.
            keyed.sort((a, b) => {
                if (a.key === null || b.key === null) return (a.key === null) - (b.key === null);
                return a.key < b.key ? -sign : (a.key > b.key ? sign : 0);
            });

            keyed.forEach(({ row }) => this.$refs.body.appendChild(row));
        },

        arrow(index) {
            return this.col === index ? (this.asc ? ' ▲' : ' ▼') : '';
        },

        // For aria-sort on the <th>, so screen readers announce the order.
        ariaSort(index) {
            return this.col === index ? (this.asc ? 'ascending' : 'descending') : 'none';
        },
    }));

    // Realized P/L chart for the dashboard. `d` is built by RealizedRangesService: per range key,
    // bucket labels plus copper per bucket (pnls) and running total (cum). Bars are the bucket's
    // P/L (green up, red down), the line is the running total on its own axis.
    window.Alpine.data('realizedChart', (d) => rangeChart(d,
        () => ({
            data: {
                labels: [],
                datasets: [
                    {
                        type: 'bar', label: d.labels.bucket, data: [], yAxisID: 'y', borderRadius: 2,
                        backgroundColor: ({ parsed }) => themeColor(parsed?.y < 0 ? '--danger' : '--success'),
                    },
                    { type: 'line', yAxisID: 'y1', ...line(d.labels.total, GOLD) },
                ],
            },
            options: rangeOptions({ y1: goldAxis({ position: 'right', grid: { display: false } }) }),
        }),
        (chart, r) => {
            const [bars, total] = chart.data.datasets;
            chart.data.labels = r.labels;
            bars.data = r.pnls.map(gold);
            total.data = r.cum.map(gold);
        }));

    // All screen: running realized P/L per game and in total on one axis (`d.ranges[range]` is
    // RealizedRangesService::buildSplit()). Each game's colour and dash come from Support\Game::chart(),
    // so lines differ without colour too; the total is thick and neutral.
    const gameLines = (d) => [
        ...d.games.map((g) => line(d.labels[g], chartColor(d.styles[g].token), d.styles[g].dash ? { borderDash: d.styles[g].dash } : {})),
        line(d.labels.total, chartText, { borderWidth: 3 }),
    ];

    window.Alpine.data('combinedChart', (d) => rangeChart(d,
        () => ({
            type: 'line',
            data: {
                labels: [],
                datasets: gameLines(d),
            },
            options: rangeOptions(),
        }),
        (chart, r) => {
            chart.data.labels = r.labels;
            [...d.games, 'total'].forEach((k, i) => { chart.data.datasets[i].data = r.cum[k].map(gold); });
        }));

    // Gold per day (GoldService::chart()): `d.days`, `d.series[game]` and `d.total` are sent once;
    // `d.ranges[range]` is where the range starts (`from`) and whether its labels show the year.
    // One line for one game; in All, one line per game (Game::chart() styles) and the total.
    // Days are UTC dates, so they are formatted in UTC, not the browser's zone.
    const dayFormat = new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric', timeZone: 'UTC' });
    const dayYearFormat = new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' });
    const dayLabel = (day, year) => (year ? dayYearFormat : dayFormat).format(new Date(`${day}T00:00:00Z`));

    window.Alpine.data('goldChart', (d) => {
        const several = d.games.length > 1;
        const keys = several ? [...d.games, 'total'] : ['total'];
        return rangeChart(d,
            () => ({
                type: 'line',
                data: {
                    labels: [],
                    datasets: several ? gameLines(d) : [line(d.labels.gold, GOLD)],
                },
                options: rangeOptions(),
            }),
            (chart, r) => {
                chart.data.labels = d.days.slice(r.from).map((day) => dayLabel(day, r.year));
                keys.forEach((k, i) => {
                    const v = k === 'total' ? d.total : d.series[k];
                    chart.data.datasets[i].data = v.slice(r.from).map((c) => (c === null ? null : gold(c)));
                });
            },
            'quarter');
    });

    // Daily counts on /stats (`d.labels` days, `d.series[key] = {label, data}`): whole numbers, so
    // the ticks are counts, not gold. One series at a time, picked by the buttons.
    window.Alpine.data('statsChart', (d) => rangeChart({ ranges: d.series }, () => ({
        type: 'bar',
        data: { labels: d.labels, datasets: [{ label: '', data: [], backgroundColor: GOLD, borderRadius: 2 }] },
        options: {
            ...chartBase,
            scales: {
                x: { grid: { display: false }, ticks: { color: chartText, maxRotation: 0, autoSkip: true, maxTicksLimit: 8, callback(v) { return String(this.getLabelForValue(v)).slice(5); } } },
                y: { beginAtZero: true, grid: { color: chartGrid }, ticks: { color: chartText, precision: 0 } },
            },
            plugins: { legend: { display: false } },
        },
    }), (chart, s) => {
        chart.data.datasets[0].label = s.label;
        chart.data.datasets[0].data = s.data;
    }, 'active'));

    // Price chart for the item page.
    // `d` is built by ItemController: x is epoch seconds, y copper per unit. The range buttons
    // only move the x window; Chart.js refits the y axis to what is visible.
    window.Alpine.data('itemChart', (d) => { let chart = null; return {
        range: 30,
        ranges: [7, 30, 90],

        endLabel: '',
        anchor: 0,

        async init() {
            // Anchor at the newest price day held (as the server does), not the clock: old scan
            // data or a fetch outage would otherwise leave the short ranges empty.
            const times = (rows) => rows.map((r) => r.ts * 1000);
            const priced = [...times(d.daily), ...d.markets.flatMap((m) => m.points.map(([ts]) => ts * 1000))];
            const all = priced.length ? priced : [...times(d.buys), ...times(d.sales)];
            const newest = all.length ? Math.max(...all) : null;
            const clock = Date.now();
            const now = newest !== null && clock - newest > DAY_MS ? newest : clock;
            if (now !== clock) this.endLabel = new Date(now).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
            this.anchor = now;
            const initialRange = this.range;
            const pts = (rows, y) => rows.map((r) => ({ x: r.ts * 1000, y: gold(y(r)), q: r.qty }));
            const series = (label, data, color, extra = {}) => line(label, color, { data, hitRadius: 8, ...extra });
            // Marker area follows the quantity, so a 500-unit sale reads bigger than a 5-unit one.
            const radius = (c) => 3 + Math.min(7, Math.sqrt(c.raw?.q ?? 1) / 2.5);
            // Reference lines are not hover targets.
            const ref = { hitRadius: 0, pointHoverRadius: 0 };
            const flat = (v) => [{ x: now - Math.max(...this.ranges) * DAY_MS, y: gold(v) }, { x: now, y: gold(v) }];

            const avg = d.steps.filter((s) => s.avg !== null).map((s) => ({ x: s.ts * 1000, y: gold(s.avg) }));
            // Runs to now while stock is held; ends at the last sale once the position is closed.
            const lastStep = d.steps[d.steps.length - 1];
            if (avg.length) avg.push({ x: lastStep.avg === null ? lastStep.ts * 1000 : now, y: avg[avg.length - 1].y });

            // Trailing 7-day mean of the daily medians; smooths the day-to-day noise.
            let sum = 0;
            const ma = d.daily.filter((r) => !r.live).map((r, i, a) => {
                sum += r.median - (i >= 7 ? a[i - 7].median : 0);
                return { x: r.ts * 1000, y: gold(sum / Math.min(i + 1, 7)) };
            });

            const sets = [
                series(d.labels.median, pts(d.daily, (r) => r.median), GOLD, { borderWidth: 2.5 }),
                series(d.labels.ma, ma, chartColor('--chart-average'), { borderWidth: 1.5, borderDash: [3, 3] }),
                series(d.labels.min, pts(d.daily, (r) => r.min), chartText, { borderWidth: 1, hidden: true }),
            ].filter((s) => s.data.length || !d.markets.length); // no empty home line beside other markets

            // The other auction houses: neutral, told apart by dash and marker shape (Game::marketLine()).
            d.markets.forEach((m) => sets.push(series(m.label, m.points.map(([ts, c]) => ({ x: ts * 1000, y: gold(c) })), chartText,
                { borderWidth: 1.5, borderDash: m.dash, pointStyle: m.shape, pointRadius: 3, pointHoverRadius: 5 })));

            if (d.typical) sets.push(series(d.labels.typical, flat(d.typical), chartText, { borderDash: [6, 4], borderWidth: 1, ...ref }));
            if (d.hist60) sets.push(series(d.labels.hist60, flat(d.hist60), REF_DIM, { borderDash: [2, 4], borderWidth: 1, ...ref }));
            if (avg.length) sets.push(series(d.labels.avg, avg, buyBlue, { stepped: 'after', borderWidth: 1.5, borderDash: [4, 3], ...ref }));

            sets.push({ type: 'scatter', label: d.labels.buys, data: pts(d.buys, (r) => r.unit), backgroundColor: buyBlue, pointRadius: radius, pointHoverRadius: 10, pointStyle: 'triangle' });
            sets.push({ type: 'scatter', label: d.labels.sales, data: pts(d.sales, (r) => r.unit), backgroundColor: saleGreen, pointRadius: radius, pointHoverRadius: 10, pointStyle: 'circle' });

            chart = await mountChart(this.$refs.canvas, {
                type: 'line',
                data: { datasets: sets },
                options: {
                    ...chartBase,
                    parsing: false,
                    interaction: { mode: 'nearest', intersect: true },
                    scales: {
                        x: {
                            type: 'linear',
                            min: now - initialRange * DAY_MS,
                            max: now,
                            grid: { color: chartGrid },
                            ticks: { color: chartText, maxTicksLimit: 8, callback: (v) => new Date(v).toLocaleDateString(undefined, { month: 'short', day: 'numeric' }) },
                        },
                        y: goldAxis({ grace: '8%' }),
                    },
                    plugins: {
                        legend: chartLegend,
                        tooltip: {
                            callbacks: {
                                title: (items) => new Date(items[0].parsed.x).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }),
                                label: (c) => goldTip(c) + (c.raw?.q ? ` × ${c.raw.q.toLocaleString()}` : ''),
                            },
                        },
                    },
                },
            });
            if (this.range !== initialRange) this.setRange(this.range);
        },

        setRange(days) {
            this.range = days;
            if (!chart) return;
            const x = chart.options.scales.x;
            x.min = this.anchor - days * DAY_MS;
            x.max = this.anchor;
            chart.update();
        },

        destroy() {
            chart?.destroy();
        },
    }; });
});
