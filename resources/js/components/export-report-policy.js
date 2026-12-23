export function firstOccurrenceType(report) {
    return report === 'new_product' ? 'NEW_PRODUCT' : report === 'new_order' ? 'NEW_ORDER' : null;
}

// Product selection belongs exclusively to the standard Weekly Report.
export function weeklyProductMode(report, selectedMode) {
    return report === 'weekly' ? selectedMode : null;
}

export function weeklyScopePayload(report, selectedMode, productNos, cvIds) {
    const mode = weeklyProductMode(report, selectedMode);
    if (mode === null) return {};
    if (mode === 'products') return { mode, product_nos: productNos };
    if (mode === 'cv') return { mode, cv_ids: cvIds };
    return { mode };
}
