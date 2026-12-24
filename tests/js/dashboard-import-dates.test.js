import { test } from 'node:test';
import assert from 'node:assert/strict';
import { importAxisLabels, importDateLabels } from '../../resources/js/components/dashboard-import-dates.js';

test('original import month/day format, multiple dates and missing', () => {
    assert.equal(importDateLabels(['2026-11-30', '2026-11-30']), '11/30');
    assert.deepEqual(importAxisLabels({ sr_dates: ['2026-11-30'], etd_dates: ['2026-12-15', '2026-12-14'] }),
        { sr: '11/30', etd: '12/14, 12/15' });
    assert.equal(importDateLabels([], true), '—');
    assert.equal(importDateLabels(['2026-12-14'], true), '12/14, —');
    assert.deepEqual(importAxisLabels({ date: '2026-11-30' }), { sr: '—', etd: '—' });
});
