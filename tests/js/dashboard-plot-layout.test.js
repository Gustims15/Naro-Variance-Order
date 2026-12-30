import test from 'node:test';
import assert from 'node:assert/strict';
import { dashboardPlotLayout } from '../../resources/js/components/dashboard-plot-layout.js';

test('all periods and grouped bars fit card widths without overlapping adjacent groups', () => {
    for (const width of [200, 288, 360, 540, 900, 1440]) {
        for (const count of [1, 2, 5, 12, 52, 365]) {
            const layout = dashboardPlotLayout(width, count, Array(count).fill(42));
            assert.equal(layout.xs.length, count);
            for (const series of [1, 2]) {
                const size = Math.min(34, layout.slot * (series === 1 ? 0.55 : 0.36));
                const halfGroup = size * (series === 1 ? 0.5 : 1.07);
                layout.xs.forEach((x, i) => {
                    assert.ok(x - halfGroup >= layout.left);
                    assert.ok(x + halfGroup <= layout.right);
                    if (i) assert.ok(layout.xs[i - 1] + halfGroup < x - halfGroup);
                });
            }
            layout.ticks.forEach((tick, i) => {
                assert.ok(tick.start >= layout.left);
                assert.ok(tick.end <= layout.right);
                if (i) assert.ok(tick.start >= layout.ticks[i - 1].end + 10);
            });
        }
    }
});

test('sparse periods retain every paired label and dense periods retain both endpoints', () => {
    assert.deepEqual(dashboardPlotLayout(900, 5, Array(5).fill(42)).ticks.map(t => t.index), [0, 1, 2, 3, 4]);
    const dense = dashboardPlotLayout(360, 52, Array(52).fill(42));
    assert.equal(dense.ticks[0].index, 0);
    assert.equal(dense.ticks.at(-1).index, 51);
    assert.ok(dense.ticks.length < 52);
});

test('long paired dates fit the available axis and resizing recalculates tick density', () => {
    const widths = Array.from({ length: 52 }, (_, i) => i % 3 ? 30 : 95);
    const small = dashboardPlotLayout(288, 52, widths);
    const large = dashboardPlotLayout(1200, 52, widths);
    assert.ok(large.ticks.length > small.ticks.length);
    const long = dashboardPlotLayout(288, 1, [600]);
    assert.equal(long.ticks.length, 1);
    assert.equal(long.ticks[0].start, long.left);
    assert.equal(long.ticks[0].end, long.right);
    assert.deepEqual(dashboardPlotLayout(288, 0, []).ticks, []);
});
