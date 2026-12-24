import test from 'node:test';
import assert from 'node:assert/strict';
import { firstOccurrenceType, weeklyProductMode, weeklyScopePayload, requiresCvOptions } from '../../resources/js/components/export-report-policy.js';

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
