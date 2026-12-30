import test from 'node:test';
import assert from 'node:assert/strict';
import { firstOccurrenceType, weeklyProductMode, weeklyScopePayload, requiresCvOptions, optionalCvMode, summaryCvPayload } from '../../resources/js/components/export-report-policy.js';

test('new reports ignore stale Weekly product mode and selections', () => {
    for (const [report, type] of [['new_product', 'NEW_PRODUCT'], ['new_order', 'NEW_ORDER']]) {
        assert.equal(firstOccurrenceType(report), type);
        for (const mode of ['all', 'products', 'cv']) {
            assert.equal(weeklyProductMode(report, mode), null);
            assert.deepEqual(weeklyScopePayload(report, mode, ['P100'], [12]), {});
        }
    }
});

test('Weekly retains all three product scopes; monthly has no Weekly product scope', () => {
    assert.deepEqual(weeklyScopePayload('weekly', 'all', ['P100'], [12]), { mode: 'all' });
    assert.deepEqual(weeklyScopePayload('weekly', 'products', ['P100'], [12]), { mode: 'products', product_nos: ['P100'] });
    assert.deepEqual(weeklyScopePayload('weekly', 'cv', ['P100'], [12]), { mode: 'cv', cv_ids: [12] });
    assert.deepEqual(weeklyScopePayload('monthly', 'cv', ['P100'], [12]), {});
    assert.deepEqual(weeklyScopePayload('monthly_summary', 'cv', ['P100'], [12]), {});
});

test('optional Monthly CV does not block export, but selected CV must be validated', () => {
    assert.equal(requiresCvOptions('monthly', null, 0), false);
    assert.equal(requiresCvOptions('monthly', null, 2), true);
    assert.equal(requiresCvOptions('weekly', 'cv', 0), true);
    assert.equal(requiresCvOptions('weekly', 'all', 2), false);
    assert.equal(requiresCvOptions('monthly_summary', null, 2), false);
});

test('Summary defaults to Family and drops stale CV selections outside Family + CV', () => {
    assert.deepEqual(summaryCvPayload(undefined, [12]), { summary_grouping: 'family' });
    assert.deepEqual(summaryCvPayload('family', [12]), { summary_grouping: 'family' });
    assert.deepEqual(summaryCvPayload('family_cv', []), { summary_grouping: 'family_cv', cv_ids: [] });
    assert.deepEqual(summaryCvPayload('family_cv', [12]), { summary_grouping: 'family_cv', cv_ids: [12] });
    assert.equal(optionalCvMode('monthly_summary'), false);
    assert.equal(optionalCvMode('monthly_summary', 'family_cv'), true);
    assert.equal(optionalCvMode('weekly', 'family_cv'), false);
});

test('Family + CV permits no selection but validates selected CV options', () => {
    assert.equal(requiresCvOptions('monthly_summary', null, 0, 'family_cv'), false);
    assert.equal(requiresCvOptions('monthly_summary', null, 2, 'family_cv'), true);
    assert.equal(requiresCvOptions('monthly_summary', null, 2, 'family'), false);
});
