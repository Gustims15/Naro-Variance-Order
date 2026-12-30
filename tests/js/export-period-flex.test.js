import test from 'node:test';
import assert from 'node:assert/strict';
import { exportOptionsUrl, exportPeriodReady } from '../../resources/js/components/export-options-cache.js';

const base = 'http://localhost/exports/options';
const scope = { customers: [4], models: [5], families: ['BODY'] };
const params = (kind, context) => exportOptionsUrl(base, kind, { ...scope, ...context }).searchParams;

test('weekly and first-occurrence weekly lookup uses all dates until a complete valid range', () => {
    for (const partial of [{}, {start:'2026-10-22'}, {end:'2026-12-14'}, {start:'2026-12-15',end:'2026-12-14'}]) {
        const context = { period:'weekly', ...partial };
        assert.equal(exportPeriodReady(context), false);
        for (const kind of ['models','families','cvs','products']) {
            const query = params(kind, context);
            assert.equal(query.has('start_date'), false);
            assert.equal(query.has('end_date'), false);
            assert.equal(query.get('customer_ids[]'), '4');
        }
    }
    const valid = {period:'weekly',start:'2026-10-22',end:'2026-12-14'};
    assert.equal(exportPeriodReady(valid), true);
    assert.equal(params('families', valid).get('start_date'), '2026-10-22');
    assert.equal(params('products', valid).get('end_date'), '2026-12-14');
});

test('monthly can look up months, family and CV before selecting a year or month', () => {
    const empty = {period:'monthly', year:'', month:''};
    assert.equal(exportPeriodReady(empty), false);
    for (const kind of ['models','months','families','cvs']) {
        assert.equal(params(kind, empty).has('time_chart_year'), false);
        assert.equal(params(kind, empty).has('time_chart_month'), false);
    }
    assert.equal(params('months', {...empty, year:'2026'}).get('time_chart_year'), '2026');
    assert.equal(params('families', {...empty, month:'12'}).get('time_chart_month'), '12');
    assert.equal(params('cvs', {...empty, month:'12'}).has('time_chart_year'), false);
    assert.equal(exportPeriodReady({...empty, month:'12'}), false);
    assert.equal(exportPeriodReady({...empty, year:'2026'}), false);
    assert.equal(exportPeriodReady({...empty, year:'2026',month:'12'}), true);
});

test('summary family options omit incomplete or reversed range and accept completed ranges', () => {
    for (const partial of [{}, {summaryStart:'2026-11'}, {summaryEnd:'2027-01'}, {summaryStart:'2027-02',summaryEnd:'2027-01'}]) {
        const context = {period:'monthly_summary', ...partial};
        assert.equal(exportPeriodReady(context), false);
        assert.equal(params('families', context).has('start_period'), false);
        assert.equal(params('families', context).has('end_period'), false);
    }
    const valid = {period:'monthly_summary',summaryStart:'2026-11',summaryEnd:'2027-01'};
    assert.equal(exportPeriodReady(valid), true);
    assert.equal(params('families',valid).get('start_period'), '2026-11');
    assert.equal(params('families',valid).get('end_period'), '2027-01');
});

test('summary CV cache keys include grouping, range, maker, lane and Family', () => {
    const context = {period:'monthly_summary',summaryGrouping:'family_cv',summaryStart:'2026-11',summaryEnd:'2027-01'};
    const query = params('cvs', context);
    assert.equal(query.get('summary_grouping'), 'family_cv');
    assert.equal(query.get('start_period'), '2026-11');
    assert.equal(query.get('end_period'), '2027-01');
    assert.equal(query.get('customer_ids[]'), '4');
    assert.equal(query.get('model_ids[]'), '5');
    assert.equal(query.get('families[]'), 'BODY');
    assert.notEqual(String(query), String(params('cvs', {...context, summaryGrouping:'family'})));
    assert.notEqual(String(query), String(params('cvs', {...context, summaryEnd:'2027-02'})));
    assert.equal(params('cvs', {...context, summaryEnd:''}).has('start_period'), false);
    assert.equal(params('cvs', {period:'monthly'}).has('summary_grouping'), false);
});
