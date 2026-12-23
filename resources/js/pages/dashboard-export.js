import { createExportMultiPicker } from '../components/export-multi-picker';
import { firstOccurrenceType, weeklyProductMode, weeklyScopePayload } from '../components/export-report-policy';
import { summaryRangeOptions } from '../components/monthly-summary-range';
import { downloadStatus } from '../components/export-download-status';
import { createExportOptionsCache, exportOptionsUrl, exportPeriodReady, canResetExportState } from '../components/export-options-cache';

// The server reports completed stages; the animation never advances the number.
function progressPresentation(data) {
    const ready = data.status === 'COMPLETED';
    const failed = ['FAILED', 'CANCELLED', 'EXPIRED'].includes(data.status);
    const labels = {
        submitting: 'Mengirim permintaan export...',
        restoring: 'Memeriksa status export...',
        queued: 'Menunggu antrean atau kesiapan data...',
        preparing: 'Menyiapkan data laporan...',
        writing: 'Membuat lembar kerja Excel...',
        saving: 'Menyimpan file Excel...',
        publishing: 'Memfinalisasi file carmaker...',
        finalizing: 'Menyiapkan file untuk download...',
        ready: 'Laporan siap diunduh',
        failed: 'Export gagal',
        expired: 'File sudah kedaluwarsa',
    };
    const raw = data.progress_percent;
    const percent = ready ? 100 : Number.isInteger(raw) ? Math.max(0, Math.min(99, raw)) : null;
    const hasCounts = Number.isInteger(data.completed) && Number.isInteger(data.total) && data.total > 0;
    return {
        state: ready ? 'ready' : failed ? 'failed' : 'working',
        title: ready ? labels.ready : failed ? (data.status === 'EXPIRED' ? labels.expired : labels.failed)
            : labels[data.progress_phase] || (data.status === 'QUEUED' ? labels.queued : 'Memproses laporan Excel...'),
        percent,
        carmakerText: hasCounts ? `${data.completed}/${data.total} Export File Selesai` : '',
        caption: ready ? 'Selesai' : failed ? 'Tidak selesai' : 'Tahapan selesai',
    };
}

export function initDashboardExport(page, getExportContext) {
    const form = page.querySelector('#dashboardExportForm');
    const opener = page.closest('.app-wrapper')?.querySelector('[data-open-modal="exportModal"]');
    if (!form || !opener) return;
    const get = id => form.querySelector(`#${id}`);
    const modal = form.closest('dialog');
    const closeButtons = modal.querySelectorAll('[data-close-modal]');
    const carmaker = createExportMultiPicker(get('exportCarMakerPicker'), () => { scopeChanged().then(() => schedulePreload()); });
    const model = get('exportModelType');
    const start = get('exportStartDate');
    const end = get('exportEndDate');
    const year = get('exportTimeChartYear');
    const month = get('exportTimeChartMonth');
    const summaryStart = get('exportSummaryStart');
    const summaryEnd = get('exportSummaryEnd');
    let summaryPeriods = [];
    const cv = createExportMultiPicker(get('exportCvPicker'), () => {}, { entity: 'CV', emptyMeansAll: false });
    const family = createExportMultiPicker(get('exportFamilyPicker'), () => {
        if (isMonthly() && !isSummary()) {
            refreshCvOptions().catch(error => message(error.message));
        } else {
            if (mode() === 'cv') refreshCvOptions().catch(error => message(error.message));
            if (mode() === 'products' && !pasted()) { cursors = [null]; products(); }
        }
    }, { entity: 'Family', valueType: 'string' });
    const status = get('exportUnavailable');
    const progress = get('exportProgress');
    const progressTrack = get('exportProgressTrack');
    const progressTitle = get('exportProgressTitle');
    const progressPercent = get('exportProgressPercent');
    const progressFill = get('exportProgressFill');
    const progressCarMakers = get('exportProgressCarMakers');
    const progressCaption = get('exportProgressCaption');
    const submit = form.querySelector('[type="submit"]');
    const selected = new Set();
    const storageKey = `nora-export-${form.dataset.userId}`;
    let codes = [], pastePage = 0, visible = [], cursors = [null], nextCursor = null;
    let initialized = false, busy = false, pending = false, batch = null, terminal = false;
    let optionsReady = false, cvOptionsReady = false;
    let optionsValidatedAt = 0;
    let requestKey = null, pollTimer = null, searchTimer = null;
    let carmakerController = null, scopeController = null, productController = null, cvController = null, pollRunning = false;
    let downloadFrame = null, downloadMonitor = null, retryBatch = null;
    const retryDownload = get('exportRetryDownload');

    const selectedReport = () => form.elements.report_period.value;
    const firstType = () => firstOccurrenceType(selectedReport());
    const reportPeriod = () => firstType() ? 'weekly' : form.elements.report_period.value;
    let previousReportPeriod = reportPeriod();
    const isSummary = () => reportPeriod() === 'monthly_summary';
    const isMonthly = () => reportPeriod() !== 'weekly';
    const mode = () => weeklyProductMode(selectedReport(), form.elements.export_mode.value);
    const pasted = () => form.elements.product_selection.value === 'paste';
    const carmakerIds = () => carmaker.ids();
    const modelIds = () => model.value && model.value !== 'all' ? [Number(model.value)] : [];
    const message = value => { status.textContent = value; status.hidden = !value; };
    function showProgress(data) {
        const view = progressPresentation(data);
        progress.hidden = false;
        progress.dataset.state = view.state;
        progressTitle.textContent = view.title;
        progressPercent.textContent = view.percent === null ? '—' : `${view.percent}%`;
        progressFill.style.width = `${view.percent ?? 0}%`;
        progressCarMakers.textContent = view.carmakerText;
        progressCaption.textContent = view.caption;
        if (view.percent === null) {
            progressTrack.removeAttribute('aria-valuenow');
        } else {
            progressTrack.setAttribute('aria-valuenow', String(view.percent));
        }
        progressTrack.setAttribute('aria-valuetext', view.percent === null ? view.title : `${view.percent}% tahapan selesai`);
    }
    function hideProgress() {
        progress.hidden = true;
        progressFill.style.width = '0%';
    }
    function persist() {
        try { sessionStorage.setItem(storageKey, JSON.stringify({ batch, requestKey })); } catch { /* Storage can be disabled. */ }
    }
    try {
        const saved = JSON.parse(sessionStorage.getItem(storageKey) || 'null');
        if (saved) ({ batch, requestKey } = saved);
        if (batch && !/^[a-f0-9-]{36}$/i.test(batch)) batch = null;
        pending = Boolean(batch);
    } catch { /* Start with an empty export state. */ }

    async function json(url, options = {}) {
        let response;
        try {
            response = await fetch(url, { credentials: 'same-origin', ...options,
                headers: { Accept: 'application/json', ...options.headers } });
        } catch (error) {
            if (error.name === 'AbortError') throw error;
            throw new Error('Koneksi ke server terganggu. Periksa koneksi dan coba kembali.');
        }
        const data = await response.json().catch(() => null);
        if (!response.ok || !data || response.redirected) {
            const retryAfter = Number.parseInt(response.headers.get('Retry-After'), 10);
            const messages = {
                401: 'Sesi login sudah berakhir. Silakan login kembali.',
                403: 'Anda tidak memiliki akses untuk melakukan export. Hubungi admin.',
                404: 'Permintaan export tidak ditemukan. Buat permintaan baru.',
                409: 'Permintaan belum siap atau sedang diproses. Coba kembali.',
                410: 'Masa unduh laporan sudah habis. Silakan export kembali.',
                419: 'Sesi login sudah berakhir. Muat ulang halaman dan login kembali.',
                422: 'Filter laporan tidak valid. Periksa kembali pilihan Anda.',
                429: `Batas permintaan tercapai. Coba kembali dalam ${retryAfter > 0 ? retryAfter : 60} detik.`,
            };
            const statusCode = response.redirected ? 401 : response.status;
            const validation = statusCode === 422 ? Object.values(data?.errors || {}).flat().join(' ') : '';
            const error = new Error(validation || messages[statusCode] ||
                (statusCode >= 500 ? 'Server gagal memproses permintaan export. Coba kembali atau hubungi admin.'
                    : 'Respons server tidak dapat dibaca. Muat ulang halaman atau coba kembali.'));
            error.status = statusCode;
            throw error;
        }
        return data;
    }
    const optionCache = createExportOptionsCache(json);
    let preloading = false;
    let preloadTimer = null;
    let preloadEpoch = 0;
    const optionBase = new URL(form.dataset.optionsUrl, location.origin).href;
    function optionContext() {
        return { period: reportPeriod(), customers: carmakerIds(),
            models: modelIds(), start: start.value, end: end.value, year: year.value, month: month.value,
            summaryStart: summaryStart.value, summaryEnd: summaryEnd.value, families: family.ids(),
            search: get('exportProductSearch').value.trim() };
    }
    function url(kind, after = null) {
        return exportOptionsUrl(optionBase, kind, optionContext(), after);
    }
    function options(kind, signal) {
        return optionCache.get(url(kind), signal);
    }
    // Only warm useful metadata for the current scope; never enumerate product
    // rows or every filter combination. One background request at a time.
    async function preloadOptions() {
        if (preloading || busy || pending || downloadMonitor || document.hidden || batch || requestKey) return;
        preloading = true;
        const epoch = preloadEpoch;
        const context = optionContext();
        if (!initialized) {
            const preferred = Number(getExportContext().carmaker.value);
            context.customers = Number.isInteger(preferred) && preferred > 0 ? [preferred] : [];
            context.models = [];
        }
        const canWarm = () => epoch === preloadEpoch && !busy && !pending && !downloadMonitor && !document.hidden;
        const load = async (kind, ctx) => {
            if (!canWarm()) throw new DOMException('Preload paused', 'AbortError');
            // Do not run expensive CV lookups speculatively. The real picker
            // still requests its exact scope when needed; this is not cached.
            if (kind === 'cvs') return { data: [] };
            return optionCache.get(exportOptionsUrl(optionBase, kind, ctx));
        };
        try {
            const modes = [context.period, ...['weekly', 'monthly', 'monthly_summary'].filter(value => value !== context.period)];
            const scopes = [];
            // Prioritize immediately visible tabs, before any deeper period choices.
            for (const period of modes) {
                const ctx = { ...context, period, families: [] };
                const makers = await load('carmakers', ctx);
                ctx.customers = ctx.customers.filter(id => makers.data.some(item => String(item.id) === String(id)));
                const models = await load('models', ctx);
                ctx.models = period === 'weekly' ? [] : ctx.models.filter(id => models.data.some(item => String(item.id) === String(id)));
                let periods = null;
                if (period === 'monthly') periods = await load('years', ctx);
                if (period === 'monthly_summary') periods = await load('periods', ctx);
                scopes.push({ ctx, periods });
            }
            for (const { ctx, periods } of scopes) {
                if (ctx.period === 'weekly') {
                    await load('families', ctx);
                    if (mode() === 'cv') await load('cvs', ctx);
                } else if (ctx.period === 'monthly') {
                    if (!exportPeriodReady(ctx)) {
                        await load('months', ctx);
                        await load('families', ctx);
                        await load('cvs', ctx);
                        continue;
                    }
                    const ids = periods.data.map(item => String(item.id)).sort((a, b) => Number(b) - Number(a));
                    const preferred = ids.includes(String(ctx.year)) ? String(ctx.year) : ids[0];
                    if (!preferred) continue;
                    // Preserve the existing year-dependent model scope; do not guess a
                    // user's year selection or auto-select a previously empty period.
                    const yearContext = { ...ctx, year: preferred };
                    const months = await load('months', yearContext);
                    const monthIds = months.data.map(item => String(item.id)).sort((a, b) => Number(b) - Number(a));
                    const warmed = [...new Set([String(ctx.month || ''), ...monthIds.slice(0, 2)])].filter(id => monthIds.includes(id)).slice(0, 2);
                    for (const value of warmed) {
                        const monthContext = { ...yearContext, month: value };
                        await load('families', monthContext);
                        await load('cvs', monthContext);
                    }
                } else {
                    const range = summaryRangeOptions(periods.data, ctx.summaryStart, ctx.summaryEnd);
                    if (range.start && range.end) {
                        const rangeContext = { ...ctx, summaryStart: range.start, summaryEnd: range.end };
                        await load('families', rangeContext);
                    }
                }
            }
        } catch { /* Optional preloading must never block the actual filter requests. */ }
        finally {
            preloading = false;
            if (epoch !== preloadEpoch && modal.open && !busy && !pending && !downloadMonitor) schedulePreload();
        }
    }
    function schedulePreload(delay = 1200) {
    preloadEpoch++;
    clearTimeout(preloadTimer);
    }
    function updateProductSelection() {
        get('exportSelectedProducts').textContent = `${selected.size} produk terpilih`;
        get('exportClearProducts').disabled = selected.size === 0;
        get('exportSelectVisible').checked = visible.length > 0 && visible.every(item => selected.has(item.id));
    }
    function modeChanged() {
        const weekly = !isMonthly();
        const productList = mode() === 'products';
        for (const [id, enabled] of [['exportProductMode', productList],
            ['exportProductList', productList && !pasted()], ['exportProductPaste', productList && pasted()]]) {
            get(id).hidden = !enabled;
            get(id).disabled = !enabled;
        }
        const showCv = reportPeriod() === 'monthly' || mode() === 'cv';
        get('exportCvMode').hidden = !showCv;
        get('exportCvMode').disabled = !showCv;
        get('weeklyPeriodFilters').hidden = !weekly;
        get('weeklyPeriodFilters').disabled = !weekly;
        get('weeklyReportType').hidden = !weekly || Boolean(firstType());
        get('weeklyReportType').disabled = !weekly || Boolean(firstType());
        get('weeklyExportMode').hidden = !weekly || Boolean(firstType());
        get('weeklyExportMode').disabled = !weekly || Boolean(firstType());
        get('monthlyPeriodFilters').hidden = weekly || isSummary();
        get('monthlyPeriodFilters').disabled = weekly || isSummary();
        get('summaryPeriodFilters').hidden = !isSummary();
        get('summaryPeriodFilters').disabled = !isSummary();
        if (showCv) get('exportCvTitle').textContent = isMonthly() ? 'CV (opsional)' : 'Berdasarkan CV';
        if (!showCv) cv.close();
        busyState();
    }
    function busyState() {
        const locked = busy || pending;
        modal.toggleAttribute('data-modal-locked', locked);
        closeButtons.forEach(button => { button.disabled = locked; });
        get('exportInputs').disabled = locked || Boolean(downloadMonitor);
        if (locked) { carmaker.close(); cv.close(); family.close(); }
        const periodReady = exportPeriodReady(optionContext());
        const needsCvOptions = reportPeriod() === 'monthly' || mode() === 'cv';
        submit.disabled = locked || Boolean(downloadMonitor) || !optionsReady || !periodReady
            || (needsCvOptions && !cvOptionsReady);
        form.setAttribute('aria-busy', String(locked));
    }
    async function refreshCvOptions() {
        if (reportPeriod() !== 'monthly' && mode() !== 'cv') return false;
        cvController?.abort();
        cvController = new AbortController();
        const controller = cvController;
        cvOptionsReady = false;
        cv.setDisabled(true);
        busyState();
        try {
            const data = await options('cvs', controller.signal);
            if (controller.signal.aborted || controller !== cvController) return false;
            cv.setOptions(data.data);
            cv.setDisabled(data.data.length === 0);
            get('exportCvEmpty').textContent = data.data.length
                ? 'CV mengikuti data masing-masing snapshot.'
                : 'Tidak ada CV sesuai filter.';
            cvOptionsReady = true;
            message('');
            busyState();
            return true;
        } catch (error) {
            if (error.name === 'AbortError' || controller.signal.aborted || controller !== cvController) return false;
            cv.setDisabled(true);
            cvOptionsReady = false;
            get('exportCvEmpty').textContent = 'Daftar CV gagal dimuat. Pilih ulang filter atau coba kembali.';
            message(error.message);
            busyState();
            return false;
        }
    }
    async function refreshCarMakers(preferred) {
        carmakerController?.abort();
        carmakerController = new AbortController();
        const controller = carmakerController;
        carmaker.setDisabled(true);
        try {
            const data = await options('carmakers', controller.signal);
            if (controller.signal.aborted || controller !== carmakerController) return false;
            const requested = preferred === undefined ? carmaker.ids() : [Number(preferred)].filter(id => Number.isInteger(id) && id > 0);
            carmaker.setOptions(data.data, preferred);
            carmaker.setDisabled(data.data.length === 0);
            if (requested.length && !requested.every(id => carmaker.ids().includes(id))) {
                initialized = true;
                optionsReady = false;
                message('CarMaker sebelumnya tidak tersedia untuk laporan ini. Pilih kembali cakupan CarMaker.');
                busyState();
                return false;
            }
            return true;
        } catch (error) {
            if (error.name !== 'AbortError' && !controller.signal.aborted && controller === carmakerController) message(error.message);
            return false;
        }
    }
    function replaceSelectOptions(select, placeholder, items, preferred) {
        select.replaceChildren(new Option(placeholder, ''), ...items.map(item => new Option(item.label, item.id)));
        const selected = String(preferred ?? '');
        select.value = items.some(item => String(item.id) === selected) ? selected : '';
    }
    async function refreshMonthlyFamilies(controller) {
        family.setDisabled(true);
        cv.setDisabled(true);
        cvOptionsReady = false;
        busyState();
        try {
            const data = await options('families', controller.signal);
            if (controller.signal.aborted || controller !== scopeController) return false;
            family.setOptions(data.data);
            family.setDisabled(data.data.length === 0);
            if (!isSummary() && (!await refreshCvOptions() || controller !== scopeController)) return false;
            return true;
        } catch (error) {
            if (error.name === 'AbortError') return false;
            if (controller.signal.aborted || controller !== scopeController) return false;
            family.setDisabled(true);
            cv.setDisabled(true);
            cvOptionsReady = false;
            message(error.message);
            busyState();
            return false;
        }
    }
    function selectSummaryEnd(preferred = summaryEnd.value) {
        const range = summaryRangeOptions(summaryPeriods, summaryStart.value, preferred);
        replaceSelectOptions(summaryEnd, 'Pilih bulan akhir', range.endOptions, range.end);
        summaryEnd.disabled = range.endOptions.length === 0;
    }
    async function refreshSummaryPeriods(controller) {
        const previousStart = summaryStart.value;
        const previousEnd = summaryEnd.value;
        summaryStart.disabled = summaryEnd.disabled = true;
        const result = await options('periods', controller.signal);
        if (controller.signal.aborted || controller !== scopeController) return false;
        const formatter = new Intl.DateTimeFormat('id-ID', { month: 'long', year: 'numeric', timeZone: 'UTC' });
        const range = summaryRangeOptions(result.data, previousStart, previousEnd);
        summaryPeriods = range.options.map(item => ({ ...item, label: formatter.format(new Date(item.id + '-01T00:00:00Z')) }));
        replaceSelectOptions(summaryStart, 'Pilih bulan awal', summaryPeriods, range.start);
        summaryStart.disabled = summaryPeriods.length === 0;
        selectSummaryEnd(range.end);
        return refreshMonthlyFamilies(controller);
    }
    async function summarySelectionChanged() {
        scopeController?.abort(); cvController?.abort(); productController?.abort();
        scopeController = new AbortController();
        const controller = scopeController;
        optionsReady = false;
        busyState();
        const ready = await refreshMonthlyFamilies(controller);
        if (!controller.signal.aborted && controller === scopeController) {
            optionsReady = ready;
            if (ready) optionsValidatedAt = Date.now();
            busyState();
        }
    }
    async function refreshMonthlyMonths(controller, preferredMonth = month.value) {
        month.disabled = true;
        family.setDisabled(true);
        cv.setDisabled(true);
        try {
            const data = await options('months', controller.signal);
            if (controller.signal.aborted || controller !== scopeController) return false;
            const monthFormatter = new Intl.DateTimeFormat('id-ID', { month: 'long', timeZone: 'UTC' });
            const localizedMonths = data.data.map(item => ({
                ...item,
                label: monthFormatter.format(new Date(Date.UTC(2020, Number(item.id) - 1, 1))),
            }));
            replaceSelectOptions(month, 'Pilih bulan', localizedMonths, preferredMonth);
            month.disabled = data.data.length === 0;
            return await refreshMonthlyFamilies(controller);
        } catch (error) {
            if (error.name === 'AbortError') return false;
            if (controller.signal.aborted || controller !== scopeController) return false;
            month.replaceChildren(new Option('Pilih bulan', ''));
            month.disabled = true;
            family.setDisabled(true);
            cv.setDisabled(true);
            cvOptionsReady = false;
            get('exportCvEmpty').textContent = 'Daftar filter gagal dimuat.';
            message(error.message);
            busyState();
            return false;
        }
    }
    function renderProducts() {
        const nodes = visible.map(item => {
            const label = document.createElement('label');
            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.checked = selected.has(item.id);
            checkbox.addEventListener('change', () => {
                if (checkbox.checked) selected.add(item.id); else selected.delete(item.id);
                updateProductSelection();
            });
            label.append(checkbox, document.createTextNode(item.label));
            return label;
        });
        get('exportProductResults').replaceChildren(...nodes);
        get('exportSelectVisible').disabled = visible.length === 0;
        get('exportProductsPrevious').disabled = cursors.length === 1;
        get('exportProductsNext').disabled = !nextCursor;
        get('exportProductState').textContent = visible.length ? `${visible.length} produk pada halaman ini.` : 'Tidak ada produk sesuai filter.';
        updateProductSelection();
    }
    async function products() {
        if (isMonthly() || mode() !== 'products' || pasted()) return;
        productController?.abort();
        productController = new AbortController();
        const controller = productController;
        visible = []; nextCursor = null; renderProducts();
        get('exportProductState').textContent = 'Memuat produk...';
        try {
            const data = await json(url('products', cursors.at(-1)), { signal: controller.signal });
            if (controller.signal.aborted || controller !== productController) return;
            visible = data.data; nextCursor = data.next;
            renderProducts();
        } catch (error) {
            if (error.name !== 'AbortError') get('exportProductState').textContent = error.message;
        }
    }
    async function scopeChanged(loadModels = true, preserveSelection = false) {
        clearTimeout(searchTimer);
        scopeController?.abort(); productController?.abort();
        cvController?.abort();
        scopeController = new AbortController();
        const controller = scopeController;
        optionsReady = false; cv.setDisabled(true); family.setDisabled(true); busyState();
        if (!preserveSelection) selected.clear();
        cursors = [null];
        if (isMonthly()) {
            const preferredYear = year.value;
            const preferredMonth = month.value;
            try {
                if (loadModels) {
                    model.disabled = true;
                    get('exportModelTypeStatus').textContent = 'Memuat model...';
                    const modelData = await options('models', controller.signal);
                    if (controller.signal.aborted || controller !== scopeController) return;
                    const preferredModel = model.value || 'all';
                    model.replaceChildren(new Option('Semua CarLane', 'all'), ...modelData.data.map(item => new Option(item.label, item.id)));
                    model.value = [...model.options].some(option => option.value === preferredModel) ? preferredModel : 'all';
                    model.disabled = false;
                    get('exportModelTypeStatus').textContent = `${modelData.data.length} CarLane tersedia.`;
                }
                if (isSummary()) {
                    const ready = await refreshSummaryPeriods(controller);
                    if (!controller.signal.aborted && controller === scopeController) {
                        optionsReady = ready;
                        if (ready) optionsValidatedAt = Date.now();
                        busyState();
                    }
                    return;
                }
                const yearData = await options('years', controller.signal);
                if (controller.signal.aborted || controller !== scopeController) return;
                replaceSelectOptions(year, 'Pilih tahun', yearData.data, preferredYear);
                year.disabled = yearData.data.length === 0;
                const ready = await refreshMonthlyMonths(controller, preferredMonth);
                if (controller.signal.aborted || controller !== scopeController) return;
                optionsReady = ready;
                if (ready) optionsValidatedAt = Date.now();
                busyState();
            } catch (error) {
                if (error.name === 'AbortError' || controller !== scopeController) return;
                if (isSummary()) {
                    summaryStart.disabled = summaryEnd.disabled = true;
                    optionsReady = false;
                    message(error.message);
                    busyState();
                    return;
                }
                model.value = 'all';
                model.disabled = false;
                get('exportModelTypeStatus').textContent = 'Semua CarLane';
                year.replaceChildren(new Option('Pilih tahun', ''));
                year.disabled = true;
                month.replaceChildren(new Option('Pilih bulan', ''));
                month.disabled = true;
                family.setDisabled(true);
                cv.setDisabled(true);
                cvOptionsReady = false;
                optionsReady = false;
                get('exportCvEmpty').textContent = 'Daftar filter gagal dimuat.';
                message(error.message);
                busyState();
            }
            return;
        }
        end.min = start.value;
        end.setCustomValidity(start.value && end.value && end.value < start.value ? 'Tanggal akhir mendahului tanggal awal.' : '');
        updateProductSelection();
        try {
            if (loadModels) {
                model.disabled = true;
                get('exportModelTypeStatus').textContent = 'Memuat model...';
                const data = await options('models', controller.signal);
                if (controller.signal.aborted || controller !== scopeController) return;
                const preferredModel = model.value;
                model.replaceChildren(new Option('Semua CarLane', 'all'), ...data.data.map(v => new Option(v.label, v.id)));
                if ([...model.options].some(option => option.value === preferredModel)) model.value = preferredModel;
                else if (preferredModel !== 'all') selected.clear();
                model.disabled = false;
                get('exportModelTypeStatus').textContent = `${data.data.length} CarLane tersedia.`;
            }
            const familyData = await options('families', controller.signal);
            if (controller.signal.aborted || controller !== scopeController) return;
            family.setOptions(familyData.data);
            if (mode() === 'cv') {
                if (!await refreshCvOptions() || controller !== scopeController) return;
            } else {
                cv.setDisabled(true);
                cvOptionsReady = false;
            }
            if (mode() === 'products' && !pasted()) await products();
            if (controller.signal.aborted || controller !== scopeController) return;
            optionsReady = true;
            optionsValidatedAt = Date.now();
            family.setDisabled(familyData.data.length === 0);
            busyState();
        } catch (error) { if (error.name !== 'AbortError') message(error.message); }
    }
    function renderPaste() {
        const pageSize = 50, offset = pastePage * pageSize;
        const list = get('exportParsedCodes');
        list.replaceChildren(...codes.slice(offset, offset + pageSize).map(code => {
            const item = document.createElement('li'); item.textContent = code; return item;
        }));
        list.hidden = codes.length === 0;
        get('exportParsedPagination').hidden = codes.length <= pageSize;
        get('exportParsedRange').textContent = `${codes.length ? offset + 1 : 0}–${Math.min(offset + pageSize, codes.length)} dari ${codes.length}`;
        get('exportParsedPrevious').disabled = pastePage === 0;
        get('exportParsedNext').disabled = offset + pageSize >= codes.length;
    }
    function parsePaste() {
        const entries = get('exportProductInput').value.split(/[\n\r\t,;]+/).map(v => v.trim()).filter(Boolean);
        codes = [...new Set(entries)]; pastePage = 0;
        get('exportPasteCounts').textContent = `Total ${entries.length} · Unik ${codes.length} · Duplikasi ${entries.length - codes.length}`;
        get('exportResetPaste').disabled = !entries.length;
        renderPaste();
    }
    function display(data) {
        pending = ['QUEUED', 'PROCESSING'].includes(data.status);
        terminal = !pending;
        showProgress(data);
        message(data.message || '');
        try {
            if (data.status === 'COMPLETED') download(batch);
        } finally {
            // A terminal report must release the lock even if download setup fails.
            if (terminal) {
                batch = requestKey = null;
                persist();
            }
            busyState();
        }
    }
    function resetFinishedExport() {
        if (!canResetExportState({ busy, pending, batch, requestKey, downloadMonitor })) return false;
        clearTimeout(pollTimer);
        terminal = false;
        retryBatch = null;
        retryDownload.hidden = true;
        hideProgress();
        delete progress.dataset.state;
        progressTitle.textContent = progressPercent.textContent = progressCarMakers.textContent = progressCaption.textContent = '';
        progressTrack.removeAttribute('aria-valuenow');
        progressTrack.removeAttribute('aria-valuetext');
        message('');
        busyState();
        return true;
    }
    async function poll() {
        clearTimeout(pollTimer);
        if (!batch || pollRunning || terminal) return;
        pollRunning = true;
        try { display(await json(`${form.dataset.baseUrl}/${batch}/status`)); }
        catch (error) {
            message(error.message);
            if (![401, 403, 404, 410, 419].includes(error.status) && pending) {
                progressCaption.textContent = 'Status terakhir · mencoba kembali';
            }
            if ([401, 403, 404, 410, 419].includes(error.status)) {
                pending = false; terminal = true; batch = requestKey = null;
                showProgress({ status: 'FAILED' });
                persist(); busyState();
            }
        } finally {
            pollRunning = false;
            if (batch && !terminal) pollTimer = setTimeout(poll, document.hidden ? 15000 : 5000);
        }
    }
    opener.addEventListener('click', async () => {
        schedulePreload(250);
        if (pending) showProgress({ status: 'PROCESSING', progress_phase: 'restoring' });
        busyState();
        if (!initialized || (!pending && !busy && !downloadMonitor && (!optionsReady || Date.now() - optionsValidatedAt >= 120000))) {
            optionsReady = false;
            busyState();
            const previouslyInitialized = initialized;
            const before = carmakerIds().join(',');
            const loaded = await refreshCarMakers(initialized ? undefined : getExportContext().carmaker.value);
            if (loaded) {
                initialized = true;
                await scopeChanged(true, previouslyInitialized && before === carmakerIds().join(','));
            }
        }
        modeChanged();
        if (!batch && requestKey) {
            try {
                const data = await json(`${form.dataset.baseUrl}/submissions/${encodeURIComponent(requestKey)}`);
                batch = data.batch_id; persist(); display(data);
            } catch (error) { if (error.status !== 404) message(error.message); }
        }
        // Dashboard attaches this handler before the shared modal opener.
        if (batch) queueMicrotask(poll);
        schedulePreload();
    });
    model.addEventListener('change', () => { scopeChanged(false).then(() => schedulePreload()); });
    [start, end].forEach(input => input.addEventListener('change', () => {
        // Existing manually selected Product Nos remain selected across period edits.
        scopeChanged(true, true).then(() => schedulePreload());
    }));
    year.addEventListener('change', () => {
        if (!initialized || !isMonthly() || isSummary()) return;
        scopeController?.abort(); productController?.abort(); cvController?.abort();
        scopeController = new AbortController();
        const controller = scopeController;
        optionsReady = false;
        busyState();
        refreshMonthlyMonths(controller).then(ready => {
            if (!controller.signal.aborted && scopeController === controller) {
                optionsReady = ready;
                if (ready) optionsValidatedAt = Date.now();
                busyState();
            }
        });
    });
    month.addEventListener('change', () => {
        if (!initialized || !isMonthly() || isSummary()) return;
        scopeController?.abort(); productController?.abort(); cvController?.abort();
        scopeController = new AbortController();
        const controller = scopeController;
        optionsReady = false;
        busyState();
        refreshMonthlyFamilies(controller).then(ready => {
            if (ready && !controller.signal.aborted && scopeController === controller) { optionsReady = true; optionsValidatedAt = Date.now(); busyState(); }
        });
    });
    summaryStart.addEventListener('change', () => {
        selectSummaryEnd(summaryEnd.value);
        summarySelectionChanged();
    });
    summaryEnd.addEventListener('change', summarySelectionChanged);
    form.addEventListener('change', event => {
        if (event.target.matches('[name="report_period"]')) {
            resetFinishedExport();
            clearTimeout(searchTimer);
            optionsReady = false;
            model.disabled = true;
            family.setDisabled(true);
            cv.setDisabled(true);
            year.disabled = month.disabled = summaryStart.disabled = summaryEnd.disabled = true;
            if (isSummary() || previousReportPeriod === 'monthly_summary') cv.setOptions([]);
            previousReportPeriod = reportPeriod();
            modeChanged();
            if (initialized || modal.open) {
                carmakerController?.abort(); scopeController?.abort(); productController?.abort(); cvController?.abort();
                const preferred = initialized ? undefined : getExportContext().carmaker.value;
                refreshCarMakers(preferred).then(loaded => {
                    if (loaded) { initialized = true; scopeChanged(); schedulePreload(); }
                });
            }
        }
        if (event.target.matches('[name="export_mode"], [name="product_selection"]')) {
            modeChanged();
            if (!isMonthly() && initialized && !optionsReady) {
                scopeChanged(false);
            } else if (!isMonthly() && initialized && optionsReady) {
                if (mode() === 'cv') refreshCvOptions().catch(error => message(error.message));
                else { cvController?.abort(); cv.setDisabled(true); cvOptionsReady = false; }
                if (mode() === 'products' && !pasted()) { cursors = [null]; products(); }
                else productController?.abort();
            }
            busyState();
        }
    });
    get('exportProductSearch').addEventListener('input', () => {
        clearTimeout(searchTimer); cursors = [null]; searchTimer = setTimeout(products, 300);
    });
    get('exportProductsNext').addEventListener('click', () => { if (nextCursor) { cursors.push(nextCursor); products(); } });
    get('exportProductsPrevious').addEventListener('click', () => { if (cursors.length > 1) { cursors.pop(); products(); } });
    get('exportSelectVisible').addEventListener('change', event => {
        visible.forEach(v => { if (event.target.checked) selected.add(v.id); else selected.delete(v.id); }); renderProducts();
    });
    get('exportClearProducts').addEventListener('click', () => { selected.clear(); renderProducts(); });
    get('exportProductInput').addEventListener('input', parsePaste);
    get('exportResetPaste').addEventListener('click', () => { get('exportProductInput').value = ''; parsePaste(); });
    get('exportParsedPrevious').addEventListener('click', () => { pastePage--; renderPaste(); });
    get('exportParsedNext').addEventListener('click', () => { pastePage++; renderPaste(); });
    function stopDownloadMonitor() {
        if (downloadMonitor) {
            clearTimeout(downloadMonitor.timer);
            downloadMonitor.controller.abort();
        }
        downloadMonitor = null;
    }
    function downloadResult(monitor, title, detail, canRetry, success = false) {
        if (downloadMonitor !== monitor) return;
        stopDownloadMonitor();
        retryBatch = canRetry ? monitor.batch : null;
        retryDownload.hidden = !retryBatch;
        progress.dataset.state = success ? 'ready' : 'failed';
        progressTitle.textContent = title;
        progressCaption.textContent = success ? 'File dikirim' : 'Pengiriman belum selesai';
        message(detail);
        busyState();
        if (success && !modal.open) resetFinishedExport();
        schedulePreload();
    }
    async function checkDownload(monitor) {
        if (downloadMonitor !== monitor) return;
        try {
            const data = await json(`${form.dataset.baseUrl}/${monitor.batch}/status`, { signal: AbortSignal.any([monitor.controller.signal, AbortSignal.timeout(10000)]) });
            if (downloadMonitor !== monitor) return;
            const state = downloadStatus(data, monitor.attempt);
            if (state === 'expired' || state === 'unavailable') {
                downloadResult(monitor, 'Download tidak dapat dilanjutkan', data.message || 'Silakan export kembali.', false);
                return;
            }
            if (state === 'sent') {
                downloadResult(monitor, 'Export selesai', 'File telah dikirim ke browser. Periksa folder download Anda.', false, true);
                return;
            }
            if (state === 'interrupted') {
                downloadResult(monitor, 'Download gagal', 'Pengiriman file terputus. Coba unduh ulang tanpa membuat laporan baru.', true);
                return;
            }
            monitor.claimed = state === 'claimed' || monitor.claimed;
        } catch (error) {
            if (downloadMonitor !== monitor) return;
            if ([401, 403, 404, 410, 419].includes(error.status)) {
                downloadResult(monitor, 'Download tidak dapat dilanjutkan', error.message, false);
                return;
            }
        }
        if (downloadMonitor !== monitor) return;
        if (Date.now() - monitor.started >= (monitor.claimed ? 300000 : 30000)) {
            downloadResult(monitor, 'Status download belum terkonfirmasi',
                'Server belum mengonfirmasi pengiriman. Periksa download browser sebelum mencoba unduh ulang.', true);
            return;
        }
        monitor.timer = setTimeout(() => checkDownload(monitor), 3000);
    }
    function download(targetBatch) {
        if (!targetBatch) return;
        stopDownloadMonitor();
        retryDownload.hidden = true;
        retryBatch = null;
        const monitor = { batch: targetBatch, attempt: crypto.randomUUID(), started: Date.now(),
            claimed: false, controller: new AbortController(), timer: null };
        downloadMonitor = monitor;
        progress.dataset.state = 'working';
        progressTitle.textContent = 'Mengirim file ke browser...';
        progressCaption.textContent = 'Menunggu konfirmasi pengiriman';
        message('');
        busyState();
        // Native streaming avoids buffering an entire XLSX/ZIP into a browser Blob.
        if (!downloadFrame) {
            downloadFrame = document.createElement('iframe');
            downloadFrame.name = `export-download-${crypto.randomUUID()}`;
            downloadFrame.title = 'Transfer laporan export';
            downloadFrame.hidden = true;
            document.body.append(downloadFrame);
        }
        const downloadForm = document.createElement('form');
        downloadForm.method = 'POST';
        downloadForm.action = `${form.dataset.baseUrl}/${targetBatch}/download`;
        downloadForm.target = downloadFrame.name;
        for (const [name, value] of [['_token', form.querySelector('[name="_token"]').value],
            ['download_attempt', monitor.attempt]]) {
            const input = document.createElement('input');
            input.type = 'hidden'; input.name = name; input.value = value;
            downloadForm.append(input);
        }
        document.body.append(downloadForm);
        try {
            downloadForm.submit();
            monitor.timer = setTimeout(() => checkDownload(monitor), 1500);
        } catch {
            downloadResult(monitor, 'Download gagal', 'Browser gagal memulai unduhan. Coba unduh ulang.', true);
        } finally {
            downloadForm.remove();
        }
    }
    retryDownload.addEventListener('click', () => {
        if (retryBatch && !busy && !pending && !downloadMonitor) download(retryBatch);
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || pending || downloadMonitor || submit.disabled || !optionsReady || !form.reportValidity()) return;
        if (!isMonthly() && mode() === 'cv' && cv.ids().length === 0) { message('Pilih minimal satu CV.'); cv.open(); return; }
        const payload = isSummary()
            ? { report_period: 'monthly_summary', report_type: 'MONTHLY_SUMMARY',
                start_period: summaryStart.value, end_period: summaryEnd.value,
                customer_ids: carmakerIds(), model_ids: modelIds(),
                families: family.ids() }
            : isMonthly()
            ? { report_period: 'monthly', report_type: 'MONTHLY', time_chart_year: Number(year.value),
                time_chart_month: Number(month.value), customer_ids: carmakerIds(), model_ids: modelIds(),
                families: family.ids(), cv_ids: cv.ids() }
            : { report_period: 'weekly', customer_ids: carmakerIds(), model_ids: modelIds(),
                start_date: start.value, end_date: end.value, families: family.ids(),
                report_type: firstType() || get('exportReportType').value };
        if (mode() !== null) {
            Object.assign(payload, weeklyScopePayload(selectedReport(), mode(), pasted() ? codes : [...selected], cv.ids()));
        }
        retryBatch = null; retryDownload.hidden = true;
        requestKey = crypto.randomUUID();
        payload.submission_key = requestKey; persist();
        terminal = false;
        busy = true; busyState(); message('');
        showProgress({ status: 'QUEUED', progress_phase: 'submitting', progress_percent: 0 });
        try {
            const data = await json(form.action, { method: 'POST', headers: { 'Content-Type': 'application/json',
                'X-CSRF-TOKEN': form.querySelector('[name="_token"]').value }, body: JSON.stringify(payload) });
            batch = data.batch_id; persist(); display(data); poll();
        } catch (error) {
            if (!pending) hideProgress();
            message(error.message);
        }
        finally { busy = false; busyState(); }
    });
    modal.addEventListener('close', () => {
        clearTimeout(pollTimer); carmaker.close(); cv.close(); family.close();
        // Closing the dialog must not cancel a stream or its confirmation monitor.
        // Completed/failed UI state is dismissed only when there is no unresolved work.
        if (!resetFinishedExport() && batch && !terminal) queueMicrotask(poll);
        busyState();
    });
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) { poll(); if (modal.open && !pending) schedulePreload(); }
    });
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        optionCache.clear();
        optionsValidatedAt = 0;
        if (modal.open && !pending) schedulePreload();
    });
    // Warm on intent, not on every dashboard visit. Clicking/keyboard activation
    // also schedules a warm-up; no extra network load for non-export users.
    opener.addEventListener('pointerenter', () => schedulePreload(250), { once: true });
    opener.addEventListener('focus', () => schedulePreload(250), { once: true });
}
