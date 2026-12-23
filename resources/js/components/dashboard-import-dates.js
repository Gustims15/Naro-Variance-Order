// Imported order header uses month/day (e.g. 10/19), without year.
// Retain ISO date values in the API; format only at presentation time.
export function importDateLabels(dates, missing = false) {
    const values = [...new Set(dates || [])].sort().map(date => {
        const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date);
        return match ? Number(match[2]) + '/' + Number(match[3]) : null;
    }).filter(Boolean);
    if (missing) values.push('—');
    return values.length ? values.join(', ') : '—';
}

export const importAxisLabels = row => ({
    etd: importDateLabels(row.etd_dates, row.etd_missing),
    sr: importDateLabels(row.sr_dates),
});
