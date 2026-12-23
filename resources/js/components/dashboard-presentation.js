const fullDate = new Intl.DateTimeFormat('id-ID', {
    day: '2-digit', month: 'short', year: 'numeric', timeZone: 'UTC',
});
const shortDate = new Intl.DateTimeFormat('id-ID', {
    day: '2-digit', month: 'short', timeZone: 'UTC',
});
const monthDate = new Intl.DateTimeFormat('id-ID', {
    month: 'long', year: 'numeric', timeZone: 'UTC',
});
const parseDate = date => new Date(date + 'T00:00:00Z');

export function dashboardSelectionLabel(select) {
    const options = select.value === 'all' ? Array.from(select.options) : Array.from(select.selectedOptions);
    const names = options.filter(option => option.value !== 'all' && option.value !== '')
        .map(option => (option.dataset.name ?? option.textContent).trim()).filter(Boolean);
    return [...new Set(names)].join(', ') || '—';
}

export function dashboardPeriodLabel(scope) {
    if (scope.mode === 'monthly') {
        if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(scope.month || '')) return 'Monthly';
        const date = parseDate(scope.month + '-01');
        return Number.isFinite(date.getTime()) ? 'Monthly · ' + monthDate.format(date) : 'Monthly';
    }
    if (!scope.start || !scope.end) return 'Weekly';
    const start = parseDate(scope.start);
    const end = parseDate(scope.end);
    if (!Number.isFinite(start.getTime()) || !Number.isFinite(end.getTime())) return 'Weekly';
    const first = start.getUTCFullYear() === end.getUTCFullYear() ? shortDate : fullDate;
    return 'Weekly · ' + first.format(start) + ' – ' + fullDate.format(end);
}

export const dashboardKpiPercent = new Intl.NumberFormat('id-ID', {
    style: 'percent', maximumFractionDigits: 0, signDisplay: 'exceptZero',
});

export const forecastActualFields = [
    ['forecast', 'Forecast Qty'], ['actual', 'Actual Qty'],
];
export const forecastActualColorTokens = ['sky', 'blue'];


export const dashboardSignedQty = new Intl.NumberFormat('id-ID', {
    maximumFractionDigits: 3, signDisplay: 'exceptZero',
});

export const orderVarianceFields = [
    ['previous_qty', 'Qty Sebelumnya'], ['current_qty', 'Qty Saat Ini'],
    ['variance', 'Variance Qty', dashboardSignedQty],
    ['rate', 'Persentase', dashboardKpiPercent],
];

export function dashboardPlotFields(fields) {
    if (fields === orderVarianceFields) return fields.filter(([key]) => key === 'variance');
    if (fields === forecastActualFields) return fields;
    return fields.slice(0, 1);
}


/** Label the existing variance and rate without recalculating either value. */
export function dashboardVarianceBarLabel(row) {
    if (row.variance == null || !Number.isFinite(Number(row.variance))) return null;
    const rate = row.rate;
    return {
        qty: dashboardSignedQty.format(row.variance),
        percent: rate == null || !Number.isFinite(Number(rate)) ? '—' : dashboardKpiPercent.format(rate),
    };
}

// Reserve label space outside the plotted range, separately from the date rows.
export function dashboardVariancePlotBounds(values, height) {
    const dateBottom = height - 50;
    return {
        top: values.some(value => value >= 0) ? 29 : 10,
        bottom: dateBottom - (values.some(value => value < 0) ? 27 : 0),
        dateBottom,
    };
}
