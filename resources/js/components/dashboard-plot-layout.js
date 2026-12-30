// Keep every observation in the plot; only thin annotations when space is tight.
export function dashboardPlotLayout(width, count, labelWidths, left = 110) {
    const right = width - 12;
    const plotWidth = Math.max(1, right - left);
    const slot = plotWidth / Math.max(1, count);
    const xs = Array.from({ length: count }, (_, i) => left + slot * (i + 0.5));
    const labels = xs.map((x, index) => {
        const size = Math.min(plotWidth, labelWidths[index] || 0);
        const center = Math.max(left + size / 2, Math.min(x, right - size / 2));
        return { index, x: center, width: size, start: center - size / 2, end: center + size / 2 };
    });
    const ticks = [];
    const last = labels.at(-1);
    for (const label of labels) {
        if (ticks.length && label.start < ticks.at(-1).end + 10) continue;
        // Reserve space for the final period whenever both endpoints fit.
        if (label.index > 0 && label !== last && label.end + 10 > last.start) continue;
        ticks.push(label);
    }
    return { left, right, slot, xs, ticks };
}
