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
        ['INCREASED', 'Meningkat', '#15966e'],
        ['DECREASED', 'Menurun', '#db515d'],
        ['UNCHANGED', 'Tetap', '#a7b8d2'],
        ['MIXED', 'Campuran', '#4982e9'],
        ['NEW_ORDER', 'Order baru', '#345ab5'],
        ['BASELINE', 'Baseline', '#cbd5e1'],
        ['RETAIN', 'Tidak muncul lagi', '#78716c'],
        ['NEEDS_REVIEW', 'Perlu ditinjau', '#7c5c9e'],
        ['NOT_COMPARABLE', 'Tidak sebanding', '#7c5c9e'],
        ['MISSING_ORDER', 'Tidak muncul lagi', '#78716c'],
        ['NO_COMPARATOR', 'Tanpa pembanding', '#cbd5e1'],
        ['NO_ENDPOINT_DATA', 'Tidak ada di pembanding', '#94a3b8'],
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

const monthFormat = new Intl.DateTimeFormat('id-ID', { month: 'long', timeZone: 'UTC' });
const orderFields = [['qty', 'Order Qty']];
const weeklyOrderFields = [...orderFields, ['snapshots', 'Snapshot']];
const comparableOrderFields = [['qty', 'Qty Produk Sebanding']];
const observationBasis = {
    paired: 'Sebanding',
    independent: 'Tanpa pasangan',
    unavailable: 'Tidak tersedia',
};
const basisFormat = { format: value => observationBasis[value] || '—' };
const actualFields = [
    ['actual', 'Actual Qty'], ['forecast', 'Forecast Qty'], ['compared', 'Data sebanding'],
    ['actual_count', 'Produk Actual'], ['forecast_count', 'Produk Forecast'], ['basis', 'Status', basisFormat],
];
const varianceFields = [['variance', 'Variance Qty', signed], ['rate', 'Perubahan', percent]];
const hasPlotData = (rows, fields) => Boolean(rows?.some(row =>
    (fields === actualFields ? fields.slice(0, 2) : fields.slice(0, 1))
        .some(([key]) => row[key] != null && Number.isFinite(Number(row[key])))));
const rowLabel = row => row.label || (row.week ? weekLabel(row.date) : formatDate(row.date));

function dateTable(rows, fields) {
    const details = element('details', 'dashboard-data-details');
    details.append(element('summary', '', 'Lihat detail angka'));
    const scroll = element('div', 'dashboard-table-scroll');
    const table = element('table', 'dashboard-data-table');
    const header = table.createTHead().insertRow();
    for (const label of ['Periode', ...fields.map(([, label]) => label)]) {
        const th = element('th', '', label);
        th.scope = 'col';
        header.append(th);
    }
    const body = table.createTBody();
    for (const row of rows) {
        const tr = body.insertRow();
        tr.insertCell().textContent = rowLabel(row);
        for (const [key, , formatter] of fields) {
            tr.insertCell().textContent = format(row[key], formatter);
        }
    }
    scroll.append(table);
    details.append(scroll);
    return details;
}

function drawPlot(canvas, rows, fields, bars) {
    const width = canvas.clientWidth;
    const height = canvas.clientHeight;
    const ctx = canvas.getContext('2d');
    if (!ctx || width < 110 || height < 90) return null;
    const scale = Math.min(window.devicePixelRatio || 1, 2);
    canvas.width = Math.round(width * scale);
    canvas.height = Math.round(height * scale);
    ctx.scale(scale, scale);
    ctx.font = '11px system-ui, sans-serif';

    const style = getComputedStyle(canvas);
    const colors = (bars ? ['blue', 'sky'] : ['blue'])
        .map(name => style.getPropertyValue('--dashboard-' + name).trim());
    const series = (fields === actualFields ? fields.slice(0, 2) : fields.slice(0, 1)).map(([key]) =>
        rows.map(row => row[key] == null ? null : Number(row[key])));
    const values = series.flat().filter(Number.isFinite);
    const low = Math.min(0, ...values);
    const high = Math.max(1, ...values);
    const raw = (high - low) / 4;
    const unit = 10 ** Math.floor(Math.log10(raw));
    const step = unit * ([1, 2, 2.5, 5, 10].find(n => n * unit >= raw) || 10);
    const min = Math.floor(low / step) * step;
    const max = Math.ceil(high / step) * step;
    const left = Math.max(38, ...[min, max].map(n => ctx.measureText(compact.format(n)).width + 11));
    const right = width - 28;
    const top = 10;
    const bottom = height - 28;
    const y = value => bottom - (value - min) / (max - min) * (bottom - top);
    const slot = (right - left) / rows.length;
    const dates = rows.map(row => parseDate(row.date).getTime());
    const span = dates.at(-1) - dates[0];
    const xs = dates.map((date, i) => bars || !span || rows[i].label
        ? left + slot * (i + 0.5)
        : left + (date - dates[0]) / span * (right - left));

    ctx.fillStyle = '#61718c';
    ctx.textAlign = 'right';
    ctx.textBaseline = 'middle';
    for (let i = 0; i <= Math.round((max - min) / step); i++) {
        const n = min + step * i;
        ctx.strokeStyle = n === 0 ? '#cbd6e7' : '#e4eaf3';
        ctx.setLineDash(n === 0 ? [] : [3, 4]);
        ctx.beginPath();
        ctx.moveTo(left, y(n));
        ctx.lineTo(right, y(n));
        ctx.stroke();
        ctx.fillText(compact.format(n), left - 7, y(n));
    }
    ctx.setLineDash([]);
    ctx.textAlign = 'center';
    ctx.textBaseline = 'top';
    let last = -Infinity;
    xs.forEach((x, i) => {
        if (x - last < 51 || (i > 0 && i < xs.length - 1 && xs.at(-1) - x < 51)) return;
        ctx.fillText(rows[i].label || axisDateFormat.format(dates[i]), Math.max(25, Math.min(width - 25, x)), bottom + 8);
        last = x;
    });

    series.forEach((data, k) => {
        ctx.fillStyle = ctx.strokeStyle = colors[k];
        if (bars) {
            const size = Math.min(34, slot * (series.length === 1 ? 0.55 : 0.36));
            data.forEach((value, i) => {
                if (value == null || !Number.isFinite(value)) return;
                const x = xs[i] + (series.length === 1 ? -0.5 : k ? 0.07 : -1.07) * size;
                ctx.fillStyle = fields === varianceFields ? (value < 0 ? '#d44f60' : '#15966e') : colors[k];
                ctx.beginPath();
                ctx.roundRect(x, Math.min(y(value), y(0)), size, Math.max(1, Math.abs(y(value) - y(0))), 2);
                ctx.fill();
            });
            return;
        }

        ctx.lineWidth = 2.5;
        // Missing observations break the line; zero remains a real observation.
        let previous = null;
        data.forEach((value, i) => {
            if (value == null || !Number.isFinite(value)) {
                previous = null;
                return;
            }
            if (previous !== null) {
                const x0 = xs[previous], x1 = xs[i];
                ctx.beginPath();
                ctx.moveTo(x0, y(data[previous]));
                ctx.lineTo(x1, y(value));
                ctx.stroke();
                const tint = ctx.createLinearGradient(0, top, 0, bottom);
                tint.addColorStop(0, 'rgba(52,91,221,.15)');
                tint.addColorStop(1, 'rgba(52,91,221,.01)');
                ctx.fillStyle = tint;
                ctx.beginPath();
                ctx.moveTo(x0, y(0));
                ctx.lineTo(x0, y(data[previous]));
                ctx.lineTo(x1, y(value));
                ctx.lineTo(x1, y(0));
                ctx.closePath();
                ctx.fill();
            }
            ctx.fillStyle = '#fff';
            ctx.beginPath();
            ctx.arc(xs[i], y(value), 3.5, 0, 2 * Math.PI);
            ctx.fill();
            ctx.stroke();
            previous = i;
        });
    });
    return { left, right, top, bottom, xs };
}

function mountPlot(container, rows, fields) {
    const bars = fields === actualFields || fields === varianceFields;
    const wrapper = element('div', 'dashboard-trend-wrap');
    const canvas = element('canvas', 'dashboard-trend-canvas');

    canvas.setAttribute(
        'aria-label',
        (fields === actualFields ? 'Actual vs Forecast. ' : fields === varianceFields ? 'Order Variance. ' : 'Order Trend. ') + 'Gunakan panah kiri atau kanan untuk memilih tanggal, atau lihat tabel angka.'
    );

    canvas.setAttribute('tabindex', '0');
    canvas.setAttribute('role', 'img');

    const line = element('div', 'dashboard-trend-crosshair');

    line.hidden = true;
    line.setAttribute('aria-hidden', 'true');

    const tooltip = element('div', 'dashboard-trend-tooltip');

    tooltip.id = container.id + 'Tooltip';
    tooltip.setAttribute('role', 'tooltip');
    tooltip.hidden = true;

    canvas.setAttribute('aria-describedby', tooltip.id);

    wrapper.append(canvas, line, tooltip);

    container.replaceChildren(wrapper);
    if (fields === actualFields) {
        const legend = element('div', 'dashboard-chart-legend');
        for (const [key, label] of fields.slice(0, 2)) {
            const item = element('span');
            item.append(element('i', 'legend-dot legend-' + key), label);
            legend.append(item);
        }
        container.append(legend);
        const hasIndependent = rows.some(row => row.basis === 'independent');
        const partial = rows.some(row => row.basis === 'independent' &&
            ['actual', 'forecast'].some(key => row[key] != null && row[key + '_count'] < row[key + '_expected']));
        const message = hasIndependent
            ? 'Jika ada pasangan, hanya Qty sebanding ditampilkan. Tanpa pasangan: Actual pertama dan Forecast terakhir sebelum Actual (atau terakhir tersedia). Tidak dihitung selisihnya.'
            : 'Hanya pasangan Qty yang valid. Tanggal tanpa pasangan tidak dihitung.';
        container.append(element('small', 'dashboard-missing', message +
            (partial ? ' Sebagian Qty tidak tersedia; angka hanya mencakup produk dengan data valid.' : '')));

    }
    container.append(dateTable(rows, fields));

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
            rowLabel(row)
        );

        const list = element(
            'div',
            'dashboard-tooltip-values'
        );

        for (const [key, label, formatter] of fields) {
            list.append(element('span', '', label), element('strong', '', format(row[key], formatter)));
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
        geometry = drawPlot(canvas, rows, fields, bars);
    }

    const observer = new ResizeObserver(redraw);

    observer.observe(canvas);
    redraw();

    return observer;
}

export function initDashboardPage() {
    const get = id => document.getElementById(id);
    const page = get('dashboardPage');
    if (!page) return;

    const customer = get('dashboardCustomer');
    const modelType = get('dashboardModelType');
    const form = get('dashboardFilterForm');
    const modal = get('filterModal');
    const start = get('dashboardStartDate');
    const end = get('dashboardEndDate');
    const year = get('dashboardYear');
    const month = get('dashboardMonth');
    const periodStatus = get('dashboardPeriodStatus');
    const apply = get('applyDashboardFilter');
    const status = get('dashboardStatus');
    const chartIds = ['orderTrendChart', 'actualForecastChart', 'orderVarianceChart', 'varianceDistributionChart'];
    const kpis = ['kpiTotalProducts', 'kpiTotalOrderQty', 'kpiNetVariance', 'kpiVarianceRate'];
    const labels = () => [customer, modelType].map(select => select.selectedOptions[0]?.textContent.trim() || '—');
    const mode = () => form.querySelector('[name="dashboard_mode"]:checked').value;
    const dateString = date => date.toISOString().slice(0, 10);
    const monday = value => {
        const date = parseDate(value);
        date.setUTCDate(date.getUTCDate() - (date.getUTCDay() + 6) % 7);
        return dateString(date);
    };
    const sunday = value => dateString(new Date(parseDate(monday(value)).getTime() + 6 * 86400000));
    let active = {customer: 'all', modelType: 'all', mode: 'weekly', start: '', end: '', month: '', labels: ['Semua Customer', 'Semua Model Type']};
    let options = {periods: [], months: []};
    let optionRequest = null;
    let summaryRequest = null;
    let optionReady = false;
    let plots = [];
    let draft = false;
    let modelSequence = 0;

    const loader = createCarModelLoader({select: modelType, status: get('dashboardModelTypeStatus'), onStateChange: validate});

    async function request(kind, scope, signal) {
        const url = new URL(page.dataset.dashboardUrl, location.href);
        url.searchParams.set('dashboard_data', kind);
        if (scope.customer !== 'all') url.searchParams.set('customer_id', scope.customer);
        if (scope.modelType !== 'all') url.searchParams.set('model_id', scope.modelType);
        if (kind === 'summary') {
            url.searchParams.set('mode', scope.mode);
            for (const field of scope.mode === 'weekly' ? ['start', 'end'] : ['month']) {
                if (scope[field]) url.searchParams.set(field, scope[field]);
            }
        }
        const response = await fetch(url, {headers: {Accept: 'application/json'}, cache: 'no-store', signal});
        if (!response.ok) throw new Error('Data dashboard tidak dapat dimuat.');
        return response.json();
    }

    function validate() {
        if (!optionReady) {
            apply.disabled = true;
            return;
        }
        if (mode() === 'monthly') {
            const value = year.value + '-' + month.value;
            apply.disabled = !options.months.includes(value);
            periodStatus.textContent = apply.disabled ? 'Tidak ada TIME CHART MONTH tersedia.' : 'Bulan mengikuti TIME CHART pada file order.';
        } else {
            const valid = Boolean(start.value && end.value && start.value <= end.value);
            const length = valid ? (parseDate(sunday(end.value)) - parseDate(monday(start.value))) / 86400000 + 1 : 0;
            apply.disabled = !valid || length > 84;
            periodStatus.textContent = !valid ? 'Pilih rentang tanggal yang valid.' : length > 84 ? 'Maksimal 12 minggu.' :
                weekLabel(monday(start.value)).split(' – ')[0] + ' – ' + formatDate(sunday(end.value)) +
                ' · ' + options.periods.filter(w => w >= monday(start.value) && w <= sunday(end.value)).length + ' minggu tersedia';
        }
    }

    function fillMonths(selected) {
        const years = [...new Set(options.months.map(value => value.slice(0, 4)))];
        year.replaceChildren(...years.map(value => new Option(value, value)));
        if (years.includes(selected.slice(0, 4))) year.value = selected.slice(0, 4);
        fillMonthNumbers(selected.slice(5));
    }

    function fillMonthNumbers(selected = '') {
        const values = options.months.filter(value => value.startsWith(year.value + '-')).map(value => value.slice(5));
        month.replaceChildren(...values.map(value => new Option(monthFormat.format(parseDate('2000-' + value + '-01')), value)));
        if (values.includes(selected)) month.value = selected;
        validate();
    }

    function changeMode() {
        get('dashboardWeeklyFields').hidden = mode() !== 'weekly';
        get('dashboardMonthlyFields').hidden = mode() !== 'monthly';
        validate();
    }

    function cancelOptions() {
        optionRequest?.abort();
        optionRequest = null;
        optionReady = false;
        apply.disabled = true;
    }

    async function loadOptions(preferred = {}) {
        cancelOptions();
        const controller = new AbortController();
        optionRequest = controller;
        periodStatus.textContent = 'Memuat periode...';
        try {
            const data = await request('periods', {customer: customer.value, modelType: modelType.value}, controller.signal);
            if (!draft || controller !== optionRequest) return;
            options = data;
            const last = data.periods[0];
            const fourWeeks = last ? dateString(new Date(parseDate(last).getTime() - 21 * 86400000)) : '';
            start.value = preferred.start || (last ? [data.periods.at(-1), fourWeeks].sort().at(-1) : '');
            end.value = preferred.end || (last ? sunday(last) : '');
            fillMonths(preferred.month || '');
            optionReady = true;
            validate();
        } catch (error) {
            if (controller !== optionRequest || controller.signal.aborted) return;
            periodStatus.textContent = error.message;
        }
    }

    async function loadModels(preferred = {}) {
        cancelOptions();
        const sequence = ++modelSequence;
        const loaded = await loader.load(customer.value, preferred.modelType || 'all');
        if (draft && sequence === modelSequence && loaded) await loadOptions(preferred);
    }

    function clear(message) {
        plots.forEach(plot => plot.disconnect());
        plots = [];
        chartIds.forEach(id => { get(id).textContent = message; });
        kpis.forEach(id => {
            get(id).textContent = '—';
            get(id).classList.remove('is-positive', 'is-negative');
        });
    }

    function updateScope(data) {
        const monthly = active.mode === 'monthly';
        if (!monthly) {
            active.start = data.start || '';
            active.end = data.end || '';
        }
        const period = monthly ? monthFormat.format(parseDate(active.month + '-01')) + ' ' + active.month.slice(0, 4) :
            active.start ? formatDate(active.start) + ' – ' + formatDate(active.end) : '—';
        get('dashboardScope').textContent = [...active.labels, monthly ? 'Monthly' : 'Weekly', period].join(' · ');
        get('dashboardProductContext').textContent = monthly ? 'Produk pada cakupan bulan laporan' : 'Produk unik pada periode SR terpilih';
        const qtyLabel = get('kpiTotalOrderQty').closest('.dashboard-kpi-card')?.querySelector('.kpi-label');
        if (qtyLabel) qtyLabel.textContent = 'Total Order Qty';
        get('dashboardQtyContext').textContent = monthly ? 'Qty TIME CHART MONTH terpilih' : 'Qty periode SR terpilih · snapshot terakhir';
        get('trendContext').textContent = monthly ? 'Qty snapshot lengkap terakhir per TIME CHART WEEK' : 'Qty SR pada tiap minggu · snapshot minggu tersebut';
        get('varianceContext').textContent = monthly ? 'Selisih awal–akhir terverifikasi per TIME CHART WEEK · produk sebanding' : 'Selisih Qty SR tiap minggu terhadap snapshot pembanding';
        get('distributionContext').textContent = monthly ? 'Perubahan total produk awal–akhir bulan' : 'Klasifikasi seluruh horizon snapshot terakhir';
    }

    function render(data) {
        clear('Belum ada data untuk filter ini.');
        updateScope(data);
        const comparableQty = data.mode === 'monthly' && data.qty_basis === 'comparable';
        if (comparableQty) {
            const qtyLabel = get('kpiTotalOrderQty').closest('.dashboard-kpi-card')?.querySelector('.kpi-label');
            if (qtyLabel) qtyLabel.textContent = 'Order Qty Sebanding';
            get('dashboardQtyContext').textContent = format(data.comparable_qty_products) + ' produk sebanding · total penuh tidak tersedia';
            get('trendContext').textContent = 'Qty produk sebanding per TIME CHART WEEK';
        } else if (data.mode === 'monthly' && data.qty_basis === 'unavailable') {
            get('dashboardQtyContext').textContent = 'Qty lengkap belum terverifikasi';
        }
        const values = [data.total_products, comparableQty ? data.comparable_qty : data.total_qty, data.net_variance, data.variance_rate];
        kpis.forEach((id, i) => {
            const node = get(id);
            node.textContent = format(values[i], [quantity, quantity, signed, percent][i]);
            node.classList.toggle('is-positive', i >= 2 && Number(values[i]) > 0);
            node.classList.toggle('is-negative', i >= 2 && Number(values[i]) < 0);
        });
        const charts = [
            [chartIds[0], data.order_trend, data.mode === 'weekly' ? weeklyOrderFields : comparableQty ? comparableOrderFields : orderFields, 'Qty lengkap belum terverifikasi pada periode ini.'],
            [chartIds[1], data.actual_forecast, actualFields, 'Belum ada Qty actual atau forecast pada periode ini.'],
            [chartIds[2], data.order_variance, varianceFields, 'Belum ada perbandingan order pada periode ini.'],
        ];
        for (const [id, rows, fields, empty] of charts) {
            const node = get(id);
            if (hasPlotData(rows, fields)) plots.push(mountPlot(node, rows, fields));
            else {
                node.textContent = empty;
                if (rows?.length) node.append(dateTable(rows, fields));
            }
        }
        renderDistribution(get(chartIds[3]), data.distribution || {});
        const unit = data.mode === 'monthly' ? 'model dengan pembanding' : 'variance snapshot terakhir siap';
        status.textContent = data.snapshot_count ? data.ready_count + '/' + data.snapshot_count + ' ' + unit +
            (data.excluded_results ? ' · ' + data.excluded_results + (data.mode === 'weekly' ? ' produk tidak sebanding (seluruh horizon)' : ' produk tidak sebanding') : '') :
            'Tidak ada snapshot aktif completed.';
        status.dataset.state = data.excluded_results || data.ready_count !== data.snapshot_count ? 'warning' : 'ready';
    }

    async function loadSummary() {
        summaryRequest?.abort();
        const controller = new AbortController();
        summaryRequest = controller;
        clear('Memuat data...');
        status.textContent = 'Memuat data...';
        status.dataset.state = 'loading';
        updateScope(active);
        try {
            const data = await request('summary', active, controller.signal);
            if (summaryRequest !== controller) return;
            render(data);
        } catch (error) {
            if (controller.signal.aborted || summaryRequest !== controller) return;
            clear('Data gagal dimuat.');
            status.textContent = error.message;
            status.dataset.state = 'error';
        }
    }

    initDashboardExport(page, () => ({customer: {select: customer, value: active.customer},
        modelType: {value: active.modelType}, period: {select: start, value: active.start}}));

    get('openFilterModal').addEventListener('click', () => {
        draft = true;
        customer.value = active.customer;
        form.querySelector('[name="dashboard_mode"][value="' + active.mode + '"]').checked = true;
        changeMode();
        loadModels(active);
    });
    customer.addEventListener('change', () => loadModels());
    modelType.addEventListener('change', () => loadOptions());
    form.querySelectorAll('[name="dashboard_mode"]').forEach(input => input.addEventListener('change', changeMode));
    [start, end].forEach(input => input.addEventListener('change', validate));
    year.addEventListener('change', () => fillMonthNumbers());
    month.addEventListener('change', validate);
    get('resetDashboardFilter').addEventListener('click', () => {
        customer.value = 'all';
        form.querySelector('[value="weekly"]').checked = true;
        changeMode();
        loadModels();
    });
    form.addEventListener('submit', event => {
        event.preventDefault();
        validate();
        if (apply.disabled) return;
        active = {customer: customer.value, modelType: modelType.value, mode: mode(),
            start: start.value, end: end.value, month: year.value + '-' + month.value, labels: labels()};
        modal.close();
        loadSummary();
    });
    modal.addEventListener('close', () => {
        draft = false;
        ++modelSequence;
        loader.cancel();
        cancelOptions();
    });
    apply.disabled = true;
    loadSummary();
}
