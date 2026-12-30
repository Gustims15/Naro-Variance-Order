export function firstOccurrenceType(report) {
    return report === 'new_product' ? 'NEW_PRODUCT' : report === 'new_order' ? 'NEW_ORDER' : null;
}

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

export function optionalCvMode(period, summaryGrouping = 'family') {
    return period === 'monthly' || (period === 'monthly_summary' && summaryGrouping === 'family_cv');
}

export function summaryCvPayload(grouping = 'family', cvIds = []) {
    return grouping === 'family_cv'
        ? { summary_grouping: grouping, cv_ids: cvIds }
        : { summary_grouping: 'family' };
}

export function requiresCvOptions(period, mode, selectedCount, summaryGrouping = 'family') {
    return optionalCvMode(period, summaryGrouping) ? selectedCount > 0 : period === 'weekly' && mode === 'cv';
}
