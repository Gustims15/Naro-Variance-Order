// Period completeness controls export, not the availability of filter options.
export function exportPeriodReady(context) {
    const period = context.period || 'weekly';
    if (period === 'monthly_summary') {
        return /^\d{4}-(0[1-9]|1[0-2])$/.test(context.summaryStart || '')
            && /^\d{4}-(0[1-9]|1[0-2])$/.test(context.summaryEnd || '')
            && context.summaryStart <= context.summaryEnd;
    }
    if (period === 'monthly') {
        return Number.isInteger(Number(context.year)) && Number(context.year) >= 1
            && Number.isInteger(Number(context.month)) && Number(context.month) >= 1 && Number(context.month) <= 12;
    }
    return /^\d{4}-\d{2}-\d{2}$/.test(context.start || '')
        && /^\d{4}-\d{2}-\d{2}$/.test(context.end || '')
        && context.start <= context.end;
}

// Page-local, bounded cache. Never persists business filter options across users/pages.
export function exportOptionsUrl(base, kind, context, after = null) {
    const result = new URL(base);
    const period = context.period || 'weekly';
    const summary = period === 'monthly_summary';
    const monthly = period !== 'weekly';
    const append = (name, values = []) => [...new Set(values.map(String))].sort()
        .forEach(value => result.searchParams.append(name + '[]', value));

    result.searchParams.set('kind', kind);
    if (monthly) result.searchParams.set('report_period', period);
    if (kind !== 'carmakers') {
        append('customer_ids', context.customers);
        if (kind !== 'models') append('model_ids', context.models);
        if (summary) {
            if (kind === 'families' && exportPeriodReady(context)) {
                result.searchParams.set('start_period', context.summaryStart);
                result.searchParams.set('end_period', context.summaryEnd);
            }
        } else if (monthly) {
            if (context.year && kind !== 'years') result.searchParams.set('time_chart_year', context.year);
            if (context.month && ['families', 'cvs'].includes(kind)) result.searchParams.set('time_chart_month', context.month);
        } else if (exportPeriodReady(context)) {
            result.searchParams.set('start_date', context.start);
            result.searchParams.set('end_date', context.end);
        }
    }
    if (kind === 'products' || kind === 'cvs') append('families', context.families);
    if (kind === 'products') {
        result.searchParams.set('search', context.search || '');
        if (after !== null) result.searchParams.set('after', after);
    }
    return result;
}

export function createExportOptionsCache(fetchJson, { ttl = 120000, limit = 64, now = Date.now } = {}) {
    const entries = new Map();
    const pending = new Map();
    let generation = 0;
    function keyOf(url) { return String(url); }
    function peek(url) {
        const key = keyOf(url);
        const hit = entries.get(key);
        if (!hit) return undefined;
        if (now() >= hit.expires) {
            entries.delete(key);
            return undefined;
        }
        entries.delete(key);
        entries.set(key, hit);
        return hit.value;
    }
    function get(url, signal) {
        if (signal?.aborted) return Promise.reject(signal.reason ?? new DOMException('Aborted', 'AbortError'));
        const cached = peek(url);
        if (cached !== undefined) return Promise.resolve(cached);
        const key = keyOf(url);
        let task = pending.get(key);
        if (!task) {
            const startedGeneration = generation;
            // The shared request belongs to the cache, not to one tab's AbortController.
            // Consumers can stop waiting independently. A failed response is never cached.
            task = Promise.resolve().then(() => fetchJson(url, { signal: AbortSignal.timeout(30000) }))
                .then(data => {
                    if (!Array.isArray(data?.data)) throw new Error('Daftar filter tidak valid.');
                    if (startedGeneration === generation) {
                        entries.set(key, { value: data, expires: now() + ttl });
                        while (entries.size > limit) entries.delete(entries.keys().next().value);
                    }
                    return data;
                }).finally(() => { if (pending.get(key) === task) pending.delete(key); });
            pending.set(key, task);
        }
        if (!signal) return task;
        return new Promise((resolve, reject) => {
            const aborted = () => reject(signal.reason ?? new DOMException('Aborted', 'AbortError'));
            signal.addEventListener('abort', aborted, { once: true });
            task.then(resolve, reject).finally(() => signal.removeEventListener('abort', aborted));
        });
    }
    return {
        get, peek,
        clear() { generation++; entries.clear(); pending.clear(); },
    };
}

// A submitted request with uncertain outcome must be restored, not erased.
export function canResetExportState({ busy, pending, batch, requestKey, downloadMonitor }) {
    return !busy && !pending && !batch && !requestKey && !downloadMonitor;
}
