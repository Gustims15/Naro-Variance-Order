import { renderOrderFamily } from '../components/dashboard-order-family';
import { initDashboardExport } from './dashboard-export';
import { createCarModelLoader } from '../components/car-model-loader';
import { importAxisLabels } from '../components/dashboard-import-dates';
import { dashboardPlotLayout } from '../components/dashboard-plot-layout';
import { dashboardIdSelected, dashboardSelectionLabel, dashboardPeriodLabel, forecastActualFields as actualFields, forecastActualColorTokens, dashboardKpiPercent, dashboardSignedQty as signed, orderVarianceFields as varianceFields, dashboardPlotFields, dashboardVarianceBarLabel, dashboardVariancePlotBounds } from '../components/dashboard-presentation';

const quantity = new Intl.NumberFormat('id-ID', {
    maximumFractionDigits: 3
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

const monthFormat = new Intl.DateTimeFormat('id-ID', { month: 'long', timeZone: 'UTC' });
const orderFields = [['qty', 'Order Qty']];
const comparableOrderFields = [['qty', 'Qty Produk Sebanding']];
const hasPlotData = (rows, fields) => Boolean(rows?.some(row =>
    dashboardPlotFields(fields)
        .some(([key]) => row[key] != null && Number.isFinite(Number(row[key])))));
const rowLabel = row => row.label || (row.week ? weekLabel(row.date) : formatDate(row.date));

function dateTable(rows, fields) {
    const details = element('details', 'dashboard-data-details');
    details.append(element('summary', '', 'Lihat detail angka'));
    const scroll = element('div', 'dashboard-table-scroll');
    const table = element('table', 'dashboard-data-table');
    const header = table.createTHead().insertRow();
    for (const label of ['Periode', 'ETD PORT', 'SR ISSUE DATE', ...fields.map(([, label]) => label)]) {
        const th = element('th', '', label);
        th.scope = 'col';
        header.append(th);
    }
    const body = table.createTBody();
    for (const row of rows) {
        const tr = body.insertRow();
        tr.insertCell().textContent = rowLabel(row);
        const dates = importAxisLabels(row);
        tr.insertCell().textContent = dates.etd;
        tr.insertCell().textContent = dates.sr;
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
    const colors = (fields === actualFields ? forecastActualColorTokens : ['blue'])
        .map(name => style.getPropertyValue('--dashboard-' + name).trim());
    const series = dashboardPlotFields(fields).map(([key]) =>
        rows.map(row => row[key] == null ? null : Number(row[key])));
    const values = series.flat().filter(Number.isFinite);
    const low = Math.min(0, ...values);
    const high = Math.max(1, ...values);
    const raw = (high - low) / 4;
    const unit = 10 ** Math.floor(Math.log10(raw));
    const step = unit * ([1, 2, 2.5, 5, 10].find(n => n * unit >= raw) || 10);
    const min = Math.floor(low / step) * step;
    const max = Math.ceil(high / step) * step;
    const left = Math.max(110, ...[min, max].map(n => ctx.measureText(compact.format(n)).width + 11));
    const labels = rows.map(importAxisLabels);
    const axisFontSize = width / rows.length < 80 ? 10 : 11;
    ctx.font = `${axisFontSize}px system-ui, sans-serif`;
    const labelWidths = labels.map(label => Math.max(ctx.measureText(label.etd).width, ctx.measureText(label.sr).width));
    const { right, slot, xs, ticks } = dashboardPlotLayout(width, rows.length, labelWidths, left);
    ctx.font = '11px system-ui, sans-serif';
    const isVariance = fields === varianceFields;
    const {top, bottom, dateBottom} = isVariance
        ? dashboardVariancePlotBounds(values, height)
        : {top: 10, bottom: height - 50, dateBottom: height - 50};
    const y = value => bottom - (value - min) / (max - min) * (bottom - top);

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
    ctx.textBaseline = 'top';
    ctx.textAlign = 'left';
    ctx.font = '600 11px system-ui, sans-serif';
    ctx.fillText('ETD PORT', 1, dateBottom + 9);
    ctx.fillText('SR ISSUE DATE', 1, dateBottom + 29);
    ctx.font = `${axisFontSize}px system-ui, sans-serif`;
    ctx.textAlign = 'center';
    ticks.forEach(({ x, index, width: labelWidth }) => {
        ctx.fillText(labels[index].etd, x, dateBottom + 9, labelWidth);
        ctx.fillText(labels[index].sr, x, dateBottom + 29, labelWidth);
    });

    series.forEach((data, k) => {
        ctx.fillStyle = ctx.strokeStyle = colors[k];
        if (bars) {
            const size = Math.min(34, slot * (series.length === 1 ? 0.55 : 0.36));
            data.forEach((value, i) => {
                if (value == null || !Number.isFinite(value)) return;
                const x = xs[i] + (series.length === 1 ? -0.5 : k ? 0.07 : -1.07) * size;
                ctx.fillStyle = fields === varianceFields ? (value === 0 ? '#94a3b8' : value < 0 ? '#d44f60' : '#15966e') : colors[k];
                ctx.beginPath();
                ctx.roundRect(x, Math.min(y(value), y(0)), size, Math.max(1, Math.abs(y(value) - y(0))), Math.min(2, size / 2));
                ctx.fill();
                if (isVariance) {
                    const label = dashboardVarianceBarLabel(rows[i]);
                    if (!label) return;
                    const labelY = value < 0 ? y(value) + 4 : y(value) - 25;
                    ctx.save();
                    ctx.textAlign = 'center';
                    ctx.textBaseline = 'top';
                    ctx.font = '600 11px system-ui, sans-serif';
                    const qtyWidth = ctx.measureText(label.qty).width;
                    ctx.font = '10px system-ui, sans-serif';
                    const percentWidth = ctx.measureText(label.percent).width;
                    if (Math.max(qtyWidth, percentWidth) + 6 > slot) {
                        ctx.restore();
                        return;
                    }
                    ctx.font = '600 11px system-ui, sans-serif';
                    ctx.fillStyle = '#14284a';
                    ctx.fillText(label.qty, xs[i], labelY, slot - 6);
                    ctx.font = '10px system-ui, sans-serif';
                    ctx.fillStyle = '#61718c';
                    ctx.fillText(label.percent, xs[i], labelY + 12, slot - 6);
                    ctx.restore();
                }
            });
            return;
        }

        ctx.lineWidth = 2.5;
        let previous = null;
        data.forEach((value, i) => {
            if (value == null || !Number.isFinite(value)) {
                previous = null;
                return;
            }
            if (previous !== null) {
                const x0 = xs[previous], x1 = xs[i];
                ctx.lineWidth = 2.5;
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
            ctx.lineWidth = Math.min(2.5, slot * 0.2);
            ctx.beginPath();
            ctx.arc(xs[i], y(value), Math.min(3.5, slot * 0.22), 0, 2 * Math.PI);
            ctx.fill();
            ctx.stroke();
            previous = i;
        });
    });
    return { left, right, top, bottom, xs };
}

function mountPlot(container, rows, fields) {
    const bars = fields === actualFields || fields === varianceFields;
    const viewport = element('div', 'dashboard-trend-viewport');
    const wrapper = element('div', 'dashboard-trend-wrap');
    const canvas = element('canvas', 'dashboard-trend-canvas' + (fields === varianceFields ? ' dashboard-variance-canvas' : ''));

    canvas.setAttribute(
        'aria-label',
        (fields === actualFields ? 'Forecast vs Actual. ' : fields === varianceFields ? 'Order Variance. ' : 'Order Trend. ') + 'Gunakan panah kiri atau kanan untuk memilih tanggal, atau lihat tabel angka.'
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

    viewport.append(wrapper);
    container.replaceChildren(viewport);
    if (fields === actualFields) {
        const legend = element('div', 'dashboard-chart-legend');
        for (const [key, label] of fields.slice(0, 2)) {
            const item = element('span');
            item.append(element('i', 'legend-dot legend-' + key), label);
            legend.append(item);
        }
        container.append(legend);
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

        const dates = importAxisLabels(row);
        list.append(element('span', '', 'ETD PORT'), element('strong', '', dates.etd),
            element('span', '', 'SR ISSUE DATE'), element('strong', '', dates.sr));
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

        const visibleLeft = viewport.scrollLeft;
        const visibleRight = Math.min(wrapper.clientWidth, visibleLeft + viewport.clientWidth);
        const proposed = px + 12 + tooltipWidth <= visibleRight ? px + 12 : px - tooltipWidth - 12;
        tooltip.style.left = Math.max(visibleLeft, Math.min(proposed, visibleRight - tooltipWidth)) + 'px';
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
    viewport.addEventListener('scroll', hide, { passive: true });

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

    const carmaker = get('dashboardCarMaker');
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
    const chartIds = ['orderTrendChart', 'actualForecastChart', 'orderVarianceChart', 'orderFamilyChart'];
    const kpis = ['kpiTotalProducts', 'kpiTotalOrderQty', 'kpiNetVariance', 'kpiVarianceRate'];
    const labels = () => [carmaker, modelType].map(dashboardSelectionLabel);
    const mode = () => form.querySelector('[name="dashboard_mode"]:checked').value;
    const dateString = date => date.toISOString().slice(0, 10);
    const monday = value => {
        const date = parseDate(value);
        date.setUTCDate(date.getUTCDate() - (date.getUTCDay() + 6) % 7);
        return dateString(date);
    };
    const sunday = value => dateString(new Date(parseDate(monday(value)).getTime() + 6 * 86400000));
    let active = null;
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
        url.searchParams.set('customer_id', scope.carmaker);
        url.searchParams.set('model_id', scope.modelType);
        if (kind === 'summary') {
            url.searchParams.set('mode', scope.mode);
            if (scope.mode === 'weekly') url.searchParams.set('compact', '1');
            for (const field of scope.mode === 'weekly' ? ['start', 'end'] : ['month']) {
                if (scope[field]) url.searchParams.set(field, scope[field]);
            }
        }
        const response = await fetch(url, {headers: {Accept: 'application/json'}, cache: 'no-store', signal});
        if (!response.ok) throw new Error('Data dashboard tidak dapat dimuat.');
        const data = await response.json();
        if (kind === 'summary' && !signal.aborted) {
            page.dataset.dashboardCache = response.headers?.get('X-NORA-Dashboard-Cache') || 'UNKNOWN';
        }
        return data;
    }

    function validate() {
        if (!dashboardIdSelected(carmaker.value) || !dashboardIdSelected(modelType.value)) {
            apply.disabled = true;
            periodStatus.textContent = 'Pilih CarMaker dan CarLane terlebih dahulu.';
            return;
        }
        if (!optionReady) {
            apply.disabled = true;
            return;
        }
        if (mode() === 'monthly') {
            const value = year.value + '-' + month.value;
            apply.disabled = !options.months.includes(value);
            periodStatus.textContent = apply.disabled ? 'Tidak ada TIME CHART MONTH tersedia.' : 'Bulan mengikuti TIME CHART pada file order.';
        } else {
            const valid = Boolean(options.periods.length && start.value && end.value && start.value <= end.value);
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

    function resetPeriods() {
        cancelOptions();
        options = {periods: [], months: []};
        start.value = end.value = '';
        year.replaceChildren();
        month.replaceChildren();
    }

    async function loadOptions(preferred = {}) {
        resetPeriods();
        if (!dashboardIdSelected(carmaker.value) || !dashboardIdSelected(modelType.value)) {
            validate();
            return;
        }
        const controller = new AbortController();
        optionRequest = controller;
        periodStatus.textContent = 'Memuat periode...';
        try {
            const data = await request('periods', {carmaker: carmaker.value, modelType: modelType.value}, controller.signal);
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
        resetPeriods();
        const sequence = ++modelSequence;
        const loaded = await loader.load(carmaker.value, preferred.modelType || '');
        if (draft && sequence === modelSequence && loaded) await loadOptions(preferred);
    }

    function clear(message) {
        get('orderFamilyContext').textContent = 'Qty SR terakhir';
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
        const makerScope = get('dashboardScopeCarMaker');
        const laneScope = get('dashboardScopeCarLane');
        const periodScope = get('dashboardScopePeriod');
        const period = dashboardPeriodLabel(active);
        for (const [node, value, description] of [
            [makerScope, active.labels[0], 'CarMaker'],
            [laneScope, active.labels[1], 'CarLane'],
            [periodScope, period, 'Periode'],
        ]) {
            node.textContent = value;
            node.title = value;
            node.setAttribute('aria-label', description + ': ' + value);
        }
        for (const id of ['kpiNetVariance', 'kpiVarianceRate']) {
            const context = get(id).closest('.dashboard-kpi-card')?.querySelector('.kpi-context');
            if (context) {
                context.textContent = 'Total Qty periode · dua snapshot terakhir';
                context.removeAttribute('title');
            }
        }
        get('dashboardProductContext').textContent = monthly ? 'Produk pada dua snapshot pembanding' : 'Produk unik pada snapshot terbaru · periode SR terpilih';
        const qtyLabel = get('kpiTotalOrderQty').closest('.dashboard-kpi-card')?.querySelector('.kpi-label');
        if (qtyLabel) qtyLabel.textContent = 'Total Order Qty';
        get('dashboardQtyContext').textContent = monthly ? 'Qty TIME CHART MONTH terpilih' : 'Qty periode SR terpilih · snapshot terbaru';
        get('trendContext').textContent = monthly ? 'Qty Time Chart Week' : 'Qty SR per minggu';
        get('varianceContext').textContent = 'Total Qty minggu ini vs minggu sebelumnya';

    }

    function render(data) {
        clear('Belum ada data untuk filter ini.');
        updateScope(data);
        const comparison = data.period_comparison;
        for (const id of ['kpiNetVariance', 'kpiVarianceRate']) {
            const context = get(id).closest('.dashboard-kpi-card')?.querySelector('.kpi-context');
            if (!context) continue;
            if (comparison?.net_variance != null) {
                context.textContent =
                    (comparison.basis === 'comparable' ? 'Qty sebanding ' : 'Qty ') +
                    format(comparison.previous_qty, quantity) + ' → ' +
                    format(comparison.current_qty, quantity);
                if (id === 'kpiVarianceRate' && comparison.variance_rate == null) {
                    context.textContent += ' · pembagi 0';
                }
            } else {
                context.textContent = 'Total Qty pembanding belum terverifikasi';
            }
            const sources = comparison?.sources || [];
            if (sources.length) context.title = sources.map(source =>
                [source.carmaker, source.carlane].filter(Boolean).join(' / ') + ': ' +
                (source.previous || '—') + ' → ' + (source.current || '—')).join('; ');
        }
        const comparableQty = data.mode === 'monthly' && data.qty_basis === 'comparable';
        if (comparableQty) {
            const qtyLabel = get('kpiTotalOrderQty').closest('.dashboard-kpi-card')?.querySelector('.kpi-label');
            if (qtyLabel) qtyLabel.textContent = 'Order Qty Sebanding';
            get('dashboardQtyContext').textContent = format(data.comparable_qty_products) + ' produk sebanding · total penuh tidak tersedia';
            get('trendContext').textContent = 'Qty produk sebanding per TIME CHART WEEK';
        } else if (data.mode === 'monthly' && data.qty_basis === 'unavailable') {
            get('dashboardQtyContext').textContent = 'Qty lengkap belum terverifikasi';
        }
        if (data.mode === 'weekly') {
            get('dashboardQtyContext').textContent =
                data.qty_basis === 'historical'
                    ? 'Qty periode SR terpilih · termasuk data historis'
                    : data.qty_basis === 'unavailable'
                        ? 'Qty lengkap belum terverifikasi'
                        : 'Qty periode SR terpilih · snapshot terbaru';

            get('trendContext').textContent =
                'Qty SR per minggu · snapshot terakhir per tanggal';
        }
        const values = [data.total_products, comparableQty ? data.comparable_qty : data.total_qty, comparison?.net_variance ?? null, comparison?.variance_rate ?? null];
        kpis.forEach((id, i) => {
            const node = get(id);
            node.textContent = format(values[i], [quantity, quantity, signed, dashboardKpiPercent][i]);
            node.classList.toggle('is-positive', i >= 2 && Number(values[i]) > 0);
            node.classList.toggle('is-negative', i >= 2 && Number(values[i]) < 0);
        });
        const charts = [
            [chartIds[0], data.order_trend, comparableQty ? comparableOrderFields : orderFields, 'Qty lengkap belum terverifikasi pada periode ini.'],
            [chartIds[1], data.actual_forecast, actualFields, 'Belum ada Qty actual atau forecast pada periode ini.'],
            [chartIds[2], data.week_over_week, varianceFields, 'Belum ada dua minggu berurutan dengan Qty tersedia.'],
        ];
        for (const [id, rows, fields, empty] of charts) {
            const node = get(id);
            if (hasPlotData(rows, fields)) plots.push(mountPlot(node, rows, fields));
            else {
                node.textContent = empty;
                if (rows?.length) node.append(dateTable(rows, fields));
            }
        }
        renderOrderFamily(get(chartIds[3]), get('orderFamilyContext'), data.order_family);
        const weekly = data.mode === 'weekly';
        const unit = data.mode === 'monthly'
            ? 'CarLane dengan pembanding'
            : 'snapshot dengan pembanding';

        const distribution = data.distribution || {};
        const needsReview = Number(distribution.NEEDS_REVIEW || 0);
        const periodOnlyCount = Number(data.period_only_review_count || 0);
        const periodOnly = weekly && Number.isSafeInteger(periodOnlyCount)
            ? Math.max(0, Math.min(needsReview, periodOnlyCount))
            : 0;

        const invalid = Number(distribution.NOT_COMPARABLE || 0)
            + needsReview - periodOnly;
        const missingPair = data.ready_count !== data.snapshot_count;
        const missingQty = weekly && data.snapshot_count > 0
            && (
                data.total_qty == null
                || Number(data.unavailable_qty_products || 0) > 0
            );

        const missingComparison = weekly && data.snapshot_count > 0
            && comparison?.net_variance == null;
        const warning = !data.snapshot_count
            || invalid > 0
            || missingPair
            || missingQty
            || missingComparison;

        status.textContent = data.snapshot_count
            ? data.ready_count + '/' + data.snapshot_count + ' ' + unit
                + (invalid ? ' · ' + format(invalid) + ' produk perlu validasi pembanding' : '')
                + (missingQty ? ' · Qty lengkap belum terverifikasi' : '')
                + (missingComparison ? ' · Qty pembanding belum terverifikasi' : '')
            : 'Tidak ada snapshot aktif completed.';

        status.dataset.state = warning ? 'warning' : 'ready';

    }

    async function loadSummary() {
        const started = performance.now();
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
            if (typeof requestAnimationFrame === 'function') {
                requestAnimationFrame(() => requestAnimationFrame(() => {
                    if (summaryRequest !== controller) return;
                    const elapsed = performance.now() - started;
                    page.dataset.dashboardMs = elapsed.toFixed(1);
                    console.info('[NORA] Dashboard ' + data.mode + ' · ' + page.dataset.dashboardCache + ' · ' + elapsed.toFixed(1) + ' ms');
                }));
            }
        } catch (error) {
            if (controller.signal.aborted || summaryRequest !== controller) return;
            clear('Data gagal dimuat.');
            status.textContent = error.message;
            status.dataset.state = 'error';
        }
    }

    initDashboardExport(page, () => ({carmaker: {value: active?.carmaker ?? ''}}));

    get('openFilterModal').addEventListener('click', () => {
        draft = true;
        const preferred = active ?? {};
        carmaker.value = preferred.carmaker ?? '';
        form.querySelector('[name="dashboard_mode"][value="' + (preferred.mode ?? 'weekly') + '"]').checked = true;
        changeMode();
        loadModels(preferred);
    });
    carmaker.addEventListener('change', () => loadModels());
    modelType.addEventListener('change', () => loadOptions());
    form.querySelectorAll('[name="dashboard_mode"]').forEach(input => input.addEventListener('change', changeMode));
    [start, end].forEach(input => input.addEventListener('change', validate));
    year.addEventListener('change', () => fillMonthNumbers());
    month.addEventListener('change', validate);
    get('resetDashboardFilter').addEventListener('click', () => {
        carmaker.value = '';
        form.querySelector('[value="weekly"]').checked = true;
        changeMode();
        loadModels();
    });
    form.addEventListener('submit', event => {
        event.preventDefault();
        validate();
        if (apply.disabled) return;
        active = {carmaker: carmaker.value, modelType: modelType.value, mode: mode(),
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
}
