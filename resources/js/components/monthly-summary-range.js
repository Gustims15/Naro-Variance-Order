// TIME CHART values include the year, even when Excel displays only the month.
export function summaryRangeOptions(items, previousStart = '', previousEnd = '') {
    const unique = [...new Map(items
        .filter(item => /^\d{4}-(0[1-9]|1[0-2])$/.test(String(item.id)))
        .map(item => [String(item.id), { ...item, id: String(item.id) }])).values()]
        .sort((a, b) => a.id.localeCompare(b.id));
    const start = unique.some(item => item.id === previousStart) ? previousStart : unique[0]?.id ?? '';
    const endOptions = unique.filter(item => item.id >= start);
    const end = endOptions.some(item => item.id === previousEnd) ? previousEnd : endOptions.at(-1)?.id ?? '';
    return { options: unique, start, endOptions, end };
}
