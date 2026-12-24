import test from 'node:test';
import assert from 'node:assert/strict';
import { dashboardSelectionLabel, dashboardPeriodLabel, forecastActualFields, forecastActualColorTokens, dashboardKpiPercent, orderVarianceFields, dashboardPlotFields, dashboardVarianceBarLabel, dashboardVariancePlotBounds } from '../../resources/js/components/dashboard-presentation.js';

const options = [
    { value: 'all', textContent: 'Semua CarLane', dataset: {} },
    { value: '5', textContent: 'ELF — ISUZU', dataset: { name: 'ELF' } },
    { value: '6', textContent: 'GIGA — ISUZU', dataset: { name: 'GIGA' } },
    { value: '7', textContent: 'GIGA — Testing', dataset: { name: 'GIGA' } },
];

test('all lanes list distinct raw names; specific lane only shows its name', () => {
    assert.equal(dashboardSelectionLabel({value: 'all', options}), 'ELF, GIGA');
    assert.equal(dashboardSelectionLabel({value: '6', selectedOptions: [options[2]]}), 'GIGA');
    assert.equal(dashboardSelectionLabel({value: 'all', options: [options[0]]}), '—');
});

test('period displays the selected report month or actual date range', () => {
    assert.equal(dashboardPeriodLabel({mode: 'monthly', month: '2027-01'}), 'Monthly · Januari 2027');
    assert.equal(dashboardPeriodLabel({mode: 'weekly', start: '2026-10-26', end: '2026-12-20'}), 'Weekly · 26 Okt – 20 Des 2026');
    assert.equal(dashboardPeriodLabel({mode: 'weekly', start: '2026-12-28', end: '2027-01-03'}), 'Weekly · 28 Des 2026 – 03 Jan 2027');
    assert.equal(dashboardPeriodLabel({mode: 'weekly'}), 'Weekly');
});

test('forecast comes first and retains light blue while actual retains blue', () => {
    assert.deepEqual(forecastActualFields, [['forecast', 'Forecast Qty'], ['actual', 'Actual Qty']]);
    assert.deepEqual(forecastActualColorTokens, ['sky', 'blue']);
});

test('KPI uses Weekly Report whole percent rounding, not raw precision', () => {
    for (const [value, label] of [
        ['-0.01775147929', '-2%'], ['0.0178', '+2%'], ['-0.0049', '0%'],
        ['0.005', '+1%'], ['-0.005', '-1%'], ['0', '0%'],
    ]) {
        assert.equal(dashboardKpiPercent.format(value), label);
    }
});


test('variance details use short Qty labels and whole percentages; bars still plot only variance', () => {
    assert.deepEqual(orderVarianceFields.map(([key, label]) => [key, label]), [
        ['previous_qty', 'Qty Sebelumnya'], ['current_qty', 'Qty Saat Ini'],
        ['variance', 'Variance Qty'], ['rate', 'Persentase'],
    ]);
    assert.deepEqual(dashboardPlotFields(orderVarianceFields).map(([key]) => key), ['variance']);
    assert.deepEqual(dashboardPlotFields(forecastActualFields).map(([key]) => key), ['forecast', 'actual']);
    assert.deepEqual(dashboardPlotFields([['qty', 'Qty']]), [['qty', 'Qty']]);
    const formatter = orderVarianceFields[3][2];
    assert.equal(formatter.format(-1720 / 11160), '-15%');
    assert.equal(formatter.format(4960 / 8190), '+61%');
    assert.equal(formatter.format(-1250 / 9440), '-13%');
});


test('variance bar labels use existing signed Qty and rate, including zero and missing rates', () => {
    assert.deepEqual(dashboardVarianceBarLabel({variance:'4960',rate:'0.6056'}), {qty:'+4.960',percent:'+61%'});
    assert.deepEqual(dashboardVarianceBarLabel({variance:'-1720',rate:'-0.1541'}), {qty:'-1.720',percent:'-15%'});
    assert.deepEqual(dashboardVarianceBarLabel({variance:0,rate:0}), {qty:'0',percent:'0%'});
    assert.deepEqual(dashboardVarianceBarLabel({variance:200,rate:null}), {qty:'+200',percent:'—'});
    assert.equal(dashboardVarianceBarLabel({variance:null,rate:null}), null);
    assert.equal(dashboardVarianceBarLabel({variance:'invalid',rate:0}), null);
});

test('variance labels have reserved room without covering the ETD/SR date rows', () => {
    const mixed = dashboardVariancePlotBounds([-5000, 0, 3000], 236);
    assert.equal(mixed.top, 29);
    assert.equal(mixed.dateBottom - mixed.bottom, 27);
    assert.ok(mixed.bottom > mixed.top);
    assert.ok(mixed.top - 25 >= 0); // highest positive label
    assert.ok(mixed.bottom + 4 + 12 + 10 <= mixed.dateBottom + 9); // deepest negative label
    const positive = dashboardVariancePlotBounds([100, 200], 236);
    assert.equal(positive.bottom, positive.dateBottom);
    const negative = dashboardVariancePlotBounds([-100, -200], 236);
    assert.equal(negative.top, 10);
});
