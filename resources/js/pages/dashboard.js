import { initDashboardExport } from './dashboard-export';
import { createCarModelLoader } from '../components/car-model-loader';

const quantity = new Intl.NumberFormat('id-ID', {
    maximumFractionDigits: 3
});

const signed = new Intl.NumberFormat('id-ID', {
    maximumFractionDigits: 3,
    signDisplay: 'exceptZero'
});

const percent = new Intl.NumberFormat('id-ID', {
    style: 'percent',
    maximumFractionDigits: 2,
    signDisplay: 'exceptZero'
});

const sharePercent = new Intl.NumberFormat('id-ID', {
    style: 'percent',
    maximumFractionDigits: 2
});

const compact = new Intl.NumberFormat('id-ID', {
    notation: 'compact',
    maximumFractionDigits: 1
});

const dateFormat = new Intl.DateTimeFormat('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    timeZone: 'UTC'
});

const axisDateFormat = new Intl.DateTimeFormat('id-ID', {
    day: '2-digit',
    month: 'short',
    timeZone: 'UTC'
});

const parseDate = date => new Date(date + 'T00:00:00Z');

const formatDate = date => dateFormat.format(parseDate(date));

const format = (value, formatter = quantity) =>
    value == null ? '—' : formatter.format(value);

const element = (tag, className = '', value) => {
    const node = document.createElement(tag);

    if (className) node.className = className;
    if (value !== undefined) node.textContent = value;

    return node;
};

function weekLabel(week) {
    const start = parseDate(week);
    const end = new Date(start.getTime() + 6 * 86400000);

    return dateFormat.format(start) + ' – ' + dateFormat.format(end);
}

function renderDistribution(container, distribution) {
    const categories = [
        ['INCREASED', 'Meningkat', '#15803d'],
        ['DECREASED', 'Menurun', '#c24141'],
        ['UNCHANGED', 'Tetap', '#94a3b8'],
        ['MIXED', 'Campuran', '#a16207'],
        ['NEW_ORDER', 'Order baru', '#345ab5'],
        ['BASELINE', 'Baseline', '#cbd5e1'],
        ['RETAIN', 'Tidak muncul lagi', '#78716c'],
        ['NEEDS_REVIEW', 'Perlu ditinjau', '#7c5c9e'],
    ];

    const known = new Set(
        categories.map(([key]) => key)
    );

    const items = categories.map(([key, label, color]) => ({
        label,
        color,
        count: Number(distribution[key] || 0),
    })).filter(item => item.count > 0);

    const other = Object.entries(distribution)
        .filter(([key]) => !known.has(key))
        .reduce((sum, [, count]) => sum + Number(count), 0);

    if (other > 0) {
        items.push({
            label: 'Lainnya',
            color: '#475569',
            count: other
        });
    }

    const total = items.reduce(
        (sum, item) => sum + item.count,
        0
    );

    if (!total) {
        container.textContent = 'Belum ada variance completed.';
        return;
    }

    let offset = 0;

    const stops = items.map(item => {
        const start = offset;

        offset += item.count / total * 100;

        return item.color + ' ' + start + '% ' + offset + '%';
    });

    const chart = element('div', 'dashboard-distribution');
    const donut = element('div', 'dashboard-donut');

    donut.style.background =
        'conic-gradient(' + stops.join(', ') + ')';

    donut.setAttribute('aria-hidden', 'true');

    const center = element('div', 'dashboard-donut-center');

    center.append(
        element('strong', '', quantity.format(total)),
        element('small', '', 'Produk Dianalisis')
    );

    donut.append(center);

    const list = element('ul', 'dashboard-dist-list');

    for (const item of items) {
        const row = element('li');
        const label = element('span', 'dashboard-dist-label');
        const dot = element('i', 'legend-dot');

        dot.style.setProperty('--dot-color', item.color);
        dot.setAttribute('aria-hidden', 'true');

        label.append(
            dot,
            element('span', '', item.label)
        );

        const values = element('span', 'dashboard-dist-values');

        values.append(
            element('strong', '', quantity.format(item.count)),
            element(
                'span',
                'dashboard-share',
                sharePercent.format(item.count / total)
            )
        );

        row.append(label, values);
        list.append(row);
    }

    chart.append(donut, list);
    container.replaceChildren(chart);
}

function renderModels(container, models, totalQty) {
    if (!models.length) {
        container.textContent = 'Belum ada data model.';
        return;
    }

    const hasShares = models.every(model =>
        model.share != null &&
        Number.isFinite(Number(model.share)) &&
        Number(model.share) >= 0 &&
        Number(model.share) <= 1
    );

    const list = element('div', 'dashboard-model-list');

    for (const model of models) {
        const row = element('div', 'dashboard-model-row');
        const info = element('div', 'dashboard-model-info');
        const values = element('span', 'dashboard-model-values');

        values.append(
            element(
                'strong',
                'dashboard-model-value',
                format(model.qty)
            ),
            element(
                'span',
                'dashboard-share',
                hasShares
                    ? format(model.share, sharePercent)
                    : '—'
            )
        );

        info.append(
            element('span', 'dashboard-model-name', model.name),
            values
        );

        row.append(info);

        if (hasShares) {
            const track = element('div', 'dashboard-model-track');
            const bar = element('div', 'dashboard-model-bar');

            bar.style.width = (Number(model.share) * 100) + '%';

            track.setAttribute('aria-hidden', 'true');
            track.append(bar);
            row.append(track);
        } else if (model.qty === null) {
            row.append(
                element(
                    'span',
                    'dashboard-missing',
                    'Quantity belum lengkap.'
                )
            );
        }

        list.append(row);
    }

    if (!hasShares) {
        list.append(
            element(
                'span',
                'dashboard-missing',
                'Persentase tidak tersedia: total Qty belum lengkap, nol, atau terdapat Qty negatif.'
            )
        );
    }

    const total = element('div', 'dashboard-model-total');

    total.append(
        element('span', '', 'Total Order Qty'),
        element('strong', '', format(totalQty))
    );

    container.replaceChildren(list, total);
}

function renderComparisonSources(container, sources) {
    container.replaceChildren();
    container.hidden = sources.length === 0;

    if (!sources.length) return;

    const label = source =>
        'Previous: ' +
        (
            source.ready
                ? (
                    source.previous
                        ? formatDate(source.previous)
                        : 'Tidak ada pembanding'
                )
                : 'Belum siap'
        ) +
        ' · Current: ' +
        formatDate(source.current);

    if (sources.length === 1) {
        container.textContent = label(sources[0]);
        return;
    }

    const details = element('details');

    details.append(
        element(
            'summary',
            '',
            'Snapshot pembanding (' + sources.length + ' customer)'
        )
    );

    const list = element('ul');

    for (const source of sources) {
        list.append(
            element(
                'li',
                '',
                source.customer + ': ' + label(source)
            )
        );
    }

    details.append(list);
    container.append(details);
}

function trendTable(rows) {
    const details = element('details', 'dashboard-data-details');

    details.append(
        element('summary', '', 'Lihat angka per tanggal')
    );

    const scroll = element('div', 'dashboard-table-scroll');
    const table = element('table', 'dashboard-data-table');
    const head = element('thead');
    const header = element('tr');

    const columns = [
        'SR Issue Date',
        'Previous',
        'Current',
        'Selisih',
        'Perubahan',
        'Data sebanding'
    ];

    for (const label of columns) {
        const th = element('th', '', label);

        th.scope = 'col';
        header.append(th);
    }

    head.append(header);

    const body = element('tbody');

    for (const row of rows) {
        const tr = element('tr');

        const values = [
            formatDate(row.date),
            format(row.previous),
            format(row.current),
            format(row.variance, signed),
            format(row.variance_rate, percent),
            quantity.format(row.compared)
        ];

        for (const value of values) {
            tr.append(element('td', '', value));
        }

        body.append(tr);
    }

    table.append(head, body);
    scroll.append(table);
    details.append(scroll);

    return details;
}

function drawTrend(canvas, rows) {
    const width = canvas.clientWidth;
    const height = canvas.clientHeight;

    if (!width || !height) return;

    const ctx = canvas.getContext('2d');

    if (!ctx) return;

    const scale = Math.min(window.devicePixelRatio || 1, 2);

    canvas.width = Math.round(width * scale);
    canvas.height = Math.round(height * scale);

    ctx.scale(scale, scale);
    ctx.font = '11px system-ui, sans-serif';

    // Floating-point hanya digunakan untuk koordinat grafik.
    const points = rows.map(row => ({
        time: parseDate(row.date).getTime(),
        previous: Number(row.previous),
        current: Number(row.current),
    }));

    const low = Math.min(
        0,
        ...points.flatMap(p => [p.previous, p.current])
    );

    const high = Math.max(
        1,
        ...points.flatMap(p => [p.previous, p.current])
    );

    const rawStep = (high - low) / 4;

    const magnitude = Math.pow(
        10,
        Math.floor(Math.log10(rawStep))
    );

    const step = (
        [1, 2, 2.5, 5, 10].find(
            n => n * magnitude >= rawStep
        ) || 10
    ) * magnitude;

    const minimum = Math.floor(low / step) * step;
    const maximum = Math.ceil(high / step) * step;

    const left = Math.max(
        42,
        ctx.measureText(compact.format(minimum)).width + 13,
        ctx.measureText(compact.format(maximum)).width + 13
    );

    const right = width - 30;
    const top = 10;
    const bottom = height - 31;

    const start = points[0].time;
    const end = points[points.length - 1].time;

    const x = t =>
        start === end
            ? (left + right) / 2
            : left + (t - start) / (end - start) * (right - left);

    const y = v =>
        bottom -
        (v - minimum) / (maximum - minimum) * (bottom - top);

    if (right <= left || bottom <= top) return null;

    ctx.fillStyle = '#64748b';
    ctx.textAlign = 'right';
    ctx.textBaseline = 'middle';

    for (
        let i = 0;
        i <= Math.round((maximum - minimum) / step);
        i++
    ) {
        const value = minimum + i * step;
        const py = y(value);

        ctx.strokeStyle = '#e2e8f0';
        ctx.lineWidth = 1;

        ctx.beginPath();
        ctx.moveTo(left, py);
        ctx.lineTo(right, py);
        ctx.stroke();

        ctx.fillText(
            compact.format(value),
            left - 7,
            py
        );
    }

    const maxLabels = Math.max(
        2,
        Math.floor((right - left) / 76)
    );

    const stride = Math.max(
        1,
        Math.ceil((points.length - 1) / (maxLabels - 1))
    );

    ctx.textAlign = 'center';
    ctx.textBaseline = 'top';

    let lastX = -Infinity;

    points.forEach((point, index) => {
        if (
            index !== 0 &&
            index !== points.length - 1 &&
            index % stride !== 0
        ) {
            return;
        }

        const px = x(point.time);

        if (px - lastX < 48 && index !== 0) return;

        ctx.fillText(
            axisDateFormat.format(new Date(point.time)),
            px,
            bottom + 9
        );

        lastX = px;
    });

    const series = [
        ['previous', '#94a3b8'],
        ['current', '#345ab5']
    ];

    for (const [key, color] of series) {
        ctx.strokeStyle = color;
        ctx.fillStyle = color;
        ctx.lineWidth = 2;
        ctx.lineJoin = 'round';

        ctx.beginPath();

        points.forEach((point, i) => {
            if (i) {
                ctx.lineTo(x(point.time), y(point[key]));
            } else {
                ctx.moveTo(x(point.time), y(point[key]));
            }
        });

        ctx.stroke();

        if (points.length < 36) {
            for (const point of points) {
                ctx.beginPath();

                ctx.arc(
                    x(point.time),
                    y(point[key]),
                    2.7,
                    0,
                    Math.PI * 2
                );

                ctx.fill();
            }
        }
    }

    return {
        left,
        right,
        top,
        bottom,
        xs: points.map(point => x(point.time))
    };
}

function createTrend(container, rows) {
    const wrapper = element('div', 'dashboard-trend-wrap');
    const canvas = element('canvas', 'dashboard-trend-canvas');

    canvas.setAttribute(
        'aria-label',
        'Order per SR Issue Date. Gunakan panah kiri atau kanan untuk memilih tanggal, atau lihat tabel angka.'
    );

    canvas.setAttribute('tabindex', '0');
    canvas.setAttribute('role', 'img');

    const line = element('div', 'dashboard-trend-crosshair');

    line.hidden = true;
    line.setAttribute('aria-hidden', 'true');

    const tooltip = element('div', 'dashboard-trend-tooltip');

    tooltip.id = 'dashboardTrendTooltip';
    tooltip.setAttribute('role', 'tooltip');
    tooltip.hidden = true;

    canvas.setAttribute('aria-describedby', tooltip.id);

    wrapper.append(canvas, line, tooltip);

    container.replaceChildren(
        wrapper,
        trendTable(rows)
    );

    let geometry = null;
    let selected = -1;

    function hide() {
        selected = -1;
        line.hidden = true;
        tooltip.hidden = true;
    }

    function show(index) {
        if (
            !geometry ||
            index < 0 ||
            index >= rows.length
        ) {
            return;
        }

        if (index === selected) return;

        selected = index;

        const row = rows[index];
        const px = geometry.xs[index];

        const heading = element(
            'strong',
            'dashboard-tooltip-heading',
            formatDate(row.date)
        );

        const list = element(
            'div',
            'dashboard-tooltip-values'
        );

        const values = [
            ['Previous Order', format(row.previous)],
            ['Current Order', format(row.current)],
            ['Variance Qty', format(row.variance, signed)],
            ['Perubahan', format(row.variance_rate, percent)],
        ];

        for (const [label, value] of values) {
            list.append(
                element('span', '', label),
                element('strong', '', value)
            );
        }

        tooltip.replaceChildren(heading, list);
        tooltip.hidden = false;

        line.style.left = px + 'px';
        line.style.top = geometry.top + 'px';

        line.style.height =
            (geometry.bottom - geometry.top) + 'px';

        line.hidden = false;

        const tooltipWidth = tooltip.offsetWidth;

        const proposed =
            px + 12 + tooltipWidth <= wrapper.clientWidth
                ? px + 12
                : px - tooltipWidth - 12;

        tooltip.style.left = Math.max(
            0,
            Math.min(
                proposed,
                wrapper.clientWidth - tooltipWidth
            )
        ) + 'px';
    }

    function pointer(event) {
        if (!geometry) return;

        const rect = canvas.getBoundingClientRect();

        const px = event.clientX - rect.left;
        const py = event.clientY - rect.top;

        if (
            px < geometry.left - 10 ||
            px > geometry.right + 10 ||
            py < geometry.top ||
            py > geometry.bottom
        ) {
            hide();
            return;
        }

        let nearest = 0;

        for (let i = 1; i < geometry.xs.length; i++) {
            if (
                Math.abs(geometry.xs[i] - px) <
                Math.abs(geometry.xs[nearest] - px)
            ) {
                nearest = i;
            }
        }

        show(nearest);
    }

    canvas.addEventListener('pointermove', pointer);
    canvas.addEventListener('pointerdown', pointer);

    canvas.addEventListener('pointerleave', event => {
        if (event.pointerType !== 'touch') hide();
    });

    canvas.addEventListener('blur', hide);

    canvas.addEventListener('keydown', event => {
        const keys = [
            'ArrowLeft',
            'ArrowRight',
            'Home',
            'End',
            'Escape'
        ];

        if (!keys.includes(event.key)) return;

        event.preventDefault();

        if (event.key === 'Escape') {
            hide();
            return;
        }

        if (event.key === 'Home') {
            show(0);
        } else if (event.key === 'End') {
            show(rows.length - 1);
        } else {
            show(
                Math.min(
                    rows.length - 1,
                    Math.max(
                        0,
                        selected < 0
                            ? 0
                            : selected +
                            (event.key === 'ArrowRight' ? 1 : -1)
                    )
                )
            );
        }
    });

    function redraw() {
        hide();
        geometry = drawTrend(canvas, rows);
    }

    const observer = new ResizeObserver(redraw);

    observer.observe(canvas);
    redraw();

    return observer;
}

export function initDashboardPage() {
    const page = document.getElementById('dashboardPage');

    if (!page) return;

    const get = id => document.getElementById(id);

    const customer = get('dashboardCustomer');
    const modelType = get('dashboardModelType');
    const period = get('dashboardPeriod');
    const modal = get('filterModal');
    const form = get('dashboardFilterForm');

    const modelStatus = get('dashboardModelTypeStatus');
    const periodStatus = get('dashboardPeriodStatus');
    const applyButton = get('applyDashboardFilter');
    const status = get('dashboardStatus');

    const kpiIds = [
        'kpiTotalProducts',
        'kpiTotalOrderQty',
        'kpiNetVariance',
        'kpiVarianceRate'
    ];

    const trendContainer = get('orderVarianceTrendChart');
    const comparisonSources = get('dashboardComparisonSources');

    const distributionContainer = get(
        'varianceDistributionChart'
    );

    const modelContainer = get('orderByModelChart');

    let active = {
        customer: 'all',
        modelType: 'all',
        period: '',
        labels: [
            'Semua Customer',
            'Semua Model Type'
        ]
    };

    let activeModelOptions = modelType.cloneNode(true);

    let activeModelStatus = {
        state: 'idle',
        message: modelStatus.textContent.trim()
    };

    let activePeriods = [];
    let modelState = 'idle';
    let periodReady = false;
    let draftOpen = false;
    let desiredWeek = '';

    let summaryController = null;
    let periodController = null;
    let trendObserver = null;
    let modelLoadSequence = 0;

    const readyStates = [
        'ready',
        'empty',
        'warning'
    ];

    const updateApply = () => {
        applyButton.disabled =
            !readyStates.includes(modelState) ||
            !periodReady;
    };

    async function request(kind, scope, signal) {
        const url = new URL(
            page.dataset.dashboardUrl,
            location.href
        );

        url.searchParams.set('dashboard_data', kind);

        if (scope.customer !== 'all') {
            url.searchParams.set(
                'customer_id',
                scope.customer
            );
        }

        if (scope.modelType !== 'all') {
            url.searchParams.set(
                'model_id',
                scope.modelType
            );
        }

        if (kind === 'summary' && scope.period) {
            url.searchParams.set(
                'week',
                scope.period
            );
        }

        const response = await fetch(url, {
            headers: {
                Accept: 'application/json'
            },
            signal,
            redirect: 'error'
        });

        if (!response.ok) {
            throw new Error(
                'Data dashboard tidak dapat dimuat.'
            );
        }

        return response.json();
    }

    function fillPeriods(weeks, preferred) {
        period.replaceChildren(
            ...weeks.map(
                week => new Option(weekLabel(week), week)
            )
        );

        if (!weeks.length) {
            period.add(
                new Option('Belum ada periode', '')
            );
        }

        period.value = weeks.includes(preferred)
            ? preferred
            : (weeks[0] || '');

        period.disabled = !weeks.length;
    }

    function setPeriodStatus(state, message) {
        periodStatus.dataset.state = state;
        periodStatus.textContent = message;

        period.setAttribute(
            'aria-busy',
            String(state === 'loading')
        );
    }

    function cancelPeriods() {
        periodController?.abort();
        periodController = null;

        periodReady = false;
        period.disabled = true;

        updateApply();
    }

    async function loadDraftPeriods() {
        cancelPeriods();

        const controller = new AbortController();

        periodController = controller;

        setPeriodStatus(
            'loading',
            'Memuat periode...'
        );

        const scope = {
            customer: customer.value,
            modelType: modelType.value || 'all'
        };

        try {
            const data = await request(
                'periods',
                scope,
                controller.signal
            );

            if (
                !draftOpen ||
                periodController !== controller
            ) {
                return;
            }

            fillPeriods(
                data.periods,
                desiredWeek
            );

            setPeriodStatus(
                data.periods.length ? 'ready' : 'empty',
                data.periods.length
                    ? data.periods.length + ' periode tersedia.'
                    : 'Belum ada snapshot untuk filter ini.'
            );

            periodReady = true;

        } catch (error) {
            if (
                controller.signal.aborted ||
                periodController !== controller
            ) {
                return;
            }

            fillPeriods([], '');

            setPeriodStatus(
                'error',
                'Periode tidak dapat dimuat. Ubah filter atau buka kembali.'
            );

        } finally {
            if (periodController === controller) {
                updateApply();
            }
        }
    }

    const modelLoader = createCarModelLoader({
        select: modelType,
        status: modelStatus,

        onStateChange(state) {
            modelState = state;

            if (!draftOpen) return;

            if (readyStates.includes(state)) {
                loadDraftPeriods();
            } else {
                cancelPeriods();

                setPeriodStatus(
                    state === 'error' ? 'error' : 'loading',
                    state === 'error'
                        ? 'Model Type tidak dapat dimuat.'
                        : 'Menunggu Model Type...'
                );
            }
        },
    });

    async function loadModels(customerId, selectedModel) {
        const sequence = ++modelLoadSequence;

        try {
            await modelLoader.load(
                customerId,
                selectedModel
            );

            if (
                !draftOpen ||
                sequence !== modelLoadSequence
            ) {
                return;
            }

            modelState = modelLoader.getState();

            // Mendukung hasil cache tanpa event tambahan.
            if (
                readyStates.includes(modelState) &&
                !periodController
            ) {
                loadDraftPeriods();
            }

        } catch {
            if (
                !draftOpen ||
                sequence !== modelLoadSequence
            ) {
                return;
            }

            modelState = 'error';

            cancelPeriods();

            setPeriodStatus(
                'error',
                'Model Type tidak dapat dimuat.'
            );
        }
    }

    initDashboardExport(page, () => ({
        customer: {
            select: customer,
            value: active.customer
        },
        modelType: {
            value: active.modelType
        },
        period: {
            select: period,
            value: active.period
        },
    }));

    function updateScope() {
        get('dashboardScope').textContent = [
            ...active.labels,
            active.period
                ? weekLabel(active.period)
                : '—'
        ].join(' · ');
    }

    function clearCharts(message) {
        trendObserver?.disconnect();
        trendObserver = null;

        renderComparisonSources(
            comparisonSources,
            []
        );

        kpiIds.forEach(id => {
            const node = get(id);

            node.textContent = '—';

            node.classList.remove(
                'is-positive',
                'is-negative'
            );
        });

        for (const container of [
            trendContainer,
            distributionContainer,
            modelContainer
        ]) {
            container.textContent = message;
        }
    }

    function setKpi(
        id,
        value,
        formatter = quantity,
        direction = false
    ) {
        const node = get(id);

        node.textContent = format(
            value,
            formatter
        );

        node.classList.toggle(
            'is-positive',
            direction && Number(value) > 0
        );

        node.classList.toggle(
            'is-negative',
            direction && Number(value) < 0
        );
    }

    function renderSummary(data) {
        if (!data.snapshot_count) {
            clearCharts(
                'Belum ada data untuk filter ini.'
            );

            status.dataset.state = 'empty';

            status.textContent =
                'Tidak ada snapshot aktif completed.';

            return;
        }

        setKpi(
            'kpiTotalProducts',
            data.total_products
        );

        setKpi(
            'kpiTotalOrderQty',
            data.total_qty
        );

        setKpi(
            'kpiNetVariance',
            data.net_variance,
            signed,
            true
        );

        setKpi(
            'kpiVarianceRate',
            data.variance_rate,
            percent,
            true
        );

        if (data.ready_count === data.snapshot_count) {
            renderDistribution(
                distributionContainer,
                data.distribution || {}
            );
        } else {
            distributionContainer.textContent =
                'Menunggu seluruh variance completed.';
        }

        renderModels(
            modelContainer,
            data.models || [],
            data.total_qty
        );

        renderComparisonSources(
            comparisonSources,
            data.comparison_sources || []
        );

        trendObserver?.disconnect();

        if (data.trend.length) {
            trendObserver = createTrend(
                trendContainer,
                data.trend
            );
        } else {
            trendContainer.textContent =
                data.ready_count < data.snapshot_count
                    ? 'Menunggu seluruh variance completed.'
                    : 'Belum ada order yang dapat dibandingkan.';
        }

        const messages = [
            data.snapshot_count + ' snapshot',
            'Variance siap ' +
                data.ready_count +
                '/' +
                data.snapshot_count
        ];

        if (data.unavailable_qty_products) {
            messages.push(
                data.unavailable_qty_products +
                ' produk dengan Qty belum lengkap'
            );
        }

        if (data.excluded_results) {
            messages.push(
                data.excluded_results +
                ' produk tidak sebanding'
            );
        }

        status.dataset.state =
            data.ready_count !== data.snapshot_count ||
            data.unavailable_qty_products ||
            data.excluded_results
                ? 'warning'
                : 'ready';

        status.textContent = messages.join(' · ');
    }

    async function loadSummary() {
        summaryController?.abort();

        const controller = new AbortController();

        summaryController = controller;

        const scope = active;

        updateScope();

        clearCharts('Memuat data...');

        status.dataset.state = 'loading';
        status.textContent = 'Memuat data...';

        try {
            const data = await request(
                'summary',
                scope,
                controller.signal
            );

            if (
                summaryController !== controller ||
                active !== scope
            ) {
                return;
            }

            activePeriods = data.periods;
            active.period = data.week || '';

            if (!draftOpen) {
                fillPeriods(
                    activePeriods,
                    active.period
                );
            }

            updateScope();
            renderSummary(data);

        } catch (error) {
            if (
                controller.signal.aborted ||
                summaryController !== controller
            ) {
                return;
            }

            clearCharts(
                'Data tidak dapat dimuat.'
            );

            status.dataset.state = 'error';

            status.textContent =
                'Data dashboard gagal dimuat. Pilih filter kembali.';
        }
    }

    customer.addEventListener('change', () => {
        desiredWeek = '';

        cancelPeriods();

        loadModels(
            customer.value,
            'all'
        );
    });

    modelType.addEventListener('change', () => {
        desiredWeek = period.value;

        if (draftOpen) {
            loadDraftPeriods();
        }
    });

    get('openFilterModal').addEventListener('click', () => {
        draftOpen = true;

        customer.value = active.customer;
        desiredWeek = active.period;

        fillPeriods(
            activePeriods,
            desiredWeek
        );

        cancelPeriods();

        loadModels(
            active.customer,
            active.modelType
        );
    });

    get('resetDashboardFilter').addEventListener('click', () => {
        customer.value = 'all';
        desiredWeek = '';

        cancelPeriods();

        loadModels(
            'all',
            'all'
        );
    });

    form.addEventListener('submit', event => {
        event.preventDefault();

        if (
            !readyStates.includes(modelState) ||
            !periodReady
        ) {
            return;
        }

        active = {
            customer: customer.value,
            modelType: modelType.value || 'all',
            period: period.value,
            labels: [customer, modelType].map(
                select =>
                    select.selectedOptions[0]
                        ?.textContent.trim() || '—'
            ),
        };

        activePeriods = Array.from(
            period.options,
            option => option.value
        ).filter(Boolean);

        activeModelOptions = modelType.cloneNode(true);
        activeModelOptions.value = active.modelType;

        activeModelStatus = {
            state: modelState,
            message: modelStatus.textContent.trim()
        };

        modal.close();

        loadSummary();
    });

    modal.addEventListener('close', () => {
        if (modal.open) return;

        draftOpen = false;

        ++modelLoadSequence;

        cancelPeriods();
        modelLoader.cancel();

        customer.value = active.customer;

        fillPeriods(
            activePeriods,
            active.period
        );

        modelType.replaceChildren(
            ...Array.from(
                activeModelOptions.options,
                option => option.cloneNode(true)
            )
        );

        modelType.value = active.modelType;
        modelType.disabled = activeModelOptions.disabled;

        modelType.setAttribute(
            'aria-busy',
            'false'
        );

        modelStatus.textContent =
            activeModelStatus.message;

        modelStatus.dataset.state =
            activeModelStatus.state;

        applyButton.disabled = true;
    });

    applyButton.disabled = true;

    loadSummary();
}