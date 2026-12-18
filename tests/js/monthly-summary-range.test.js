import test from 'node:test';
import assert from 'node:assert/strict';
import { summaryRangeOptions } from '../../resources/js/components/monthly-summary-range.js';

const months = ['2027-02', '2026-12', '2027-01', '2026-11', '2027-01'].map(id => ({ id }));
test('month range defaults to the full available horizon in chronological order', () => {
    const range = summaryRangeOptions(months);
    assert.deepEqual(range.options.map(item => item.id), ['2026-11', '2026-12', '2027-01', '2027-02']);
    assert.equal(range.start, '2026-11');
    assert.equal(range.end, '2027-02');
});
test('a single selected month stays a single month across year boundaries', () => {
    const range = summaryRangeOptions(months, '2027-01', '2027-01');
    assert.equal(range.start, range.end);
    assert.deepEqual(range.endOptions.map(item => item.id), ['2027-01', '2027-02']);
});
test('an invalid prior endpoint is replaced and no-data scope is empty', () => {
    const range = summaryRangeOptions(months, '2027-02', '2026-12');
    assert.equal(range.end, '2027-02');
    assert.deepEqual(summaryRangeOptions([]), { options: [], start: '', endOptions: [], end: '' });
});
