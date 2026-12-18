import { createExportMultiPicker } from '../components/export-multi-picker';
import { summaryRangeOptions } from '../components/monthly-summary-range';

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
    const carmaker = createExportMultiPicker(get('exportCarMakerPicker'), () => { scopeChanged(); });
    const model = get('exportModelType');
    const start = get('exportStartDate');
    const end = get('exportEndDate');
    const year = get('exportTimeChartYear');
    const month = get('exportTimeChartMonth');
    const summaryStart = get('exportSummaryStart');
    const summaryEnd = get('exportSummaryEnd');
    const summaryGrouping = get('exportSummaryGrouping');
    let summaryPeriods = [];
    const cv = createExportMultiPicker(get('exportCvPicker'), () => {}, { entity: 'CV', emptyMeansAll: false });
    const family = createExportMultiPicker(get('exportFamilyPicker'), () => {
        if (isMonthly()) {
            refreshCvOptions().catch(error => message(error.message));
        } else {
            refreshCvOptions().catch(error => message(error.message));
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
    let requestKey = null, pollTimer = null, searchTimer = null;
    let carmakerController = null, scopeController = null, productController = null, cvController = null, pollRunning = false;
    let downloadFrame = null;

    const mode = () => form.elements.export_mode.value;
    const reportPeriod = () => form.elements.report_period.value;
    let previousReportPeriod = reportPeriod();
    const isSummary = () => reportPeriod() === 'monthly_summary';
    const isMonthly = () => reportPeriod() !== 'weekly';
    const summaryUsesCv = () => summaryGrouping.value === 'family_cv';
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
        const response = await fetch(url, { credentials: 'same-origin', ...options,
            headers: { Accept: 'application/json', ...options.headers } });
        const data = await response.json();
        if (!response.ok) {
            const retryAfter = Number.parseInt(response.headers.get('Retry-After'), 10);
            const error = new Error(response.status === 429
                ? `Batas permintaan tercapai. Coba kembali dalam ${retryAfter > 0 ? retryAfter : 60} detik.`
                : Object.values(data.errors || {}).flat().join(' ') || 'Permintaan export gagal. Coba kembali.');
            error.status = response.status;
            throw error;
        }
        return data;
    }
    function url(kind, after = null) {
        const result = new URL(form.dataset.optionsUrl, location.origin);
        result.searchParams.set('kind', kind);
        if (isMonthly()) result.searchParams.set('report_period', reportPeriod());
        if (isSummary()) result.searchParams.set('summary_grouping', summaryGrouping.value);
        if (kind !== 'carmakers') {
            carmakerIds().forEach(id => result.searchParams.append('customer_ids[]', id));
            if (kind !== 'models') modelIds().forEach(id => result.searchParams.append('model_ids[]', id));
            if (isSummary()) {
                if (['families', 'cvs'].includes(kind)) {
                    result.searchParams.set('start_period', summaryStart.value);
                    result.searchParams.set('end_period', summaryEnd.value);
                }
            } else if (isMonthly()) {
                if (year.value && kind !== 'years') result.searchParams.set('time_chart_year', year.value);
                if (month.value && ['families', 'cvs'].includes(kind)) result.searchParams.set('time_chart_month', month.value);
            } else {
                if (start.value) result.searchParams.set('start_date', start.value);
                if (end.value) result.searchParams.set('end_date', end.value);
            }
        }
        if ((kind === 'products' || kind === 'cvs') && (!isMonthly() || kind === 'cvs')) {
            family.ids().forEach(value => result.searchParams.append('families[]', value));
        }
        if (kind === 'products') {
            result.searchParams.set('search', get('exportProductSearch').value.trim());
            if (after !== null) result.searchParams.set('after', after);
        }
        return result;
    }
    function updateProductSelection() {
        get('exportSelectedProducts').textContent = `${selected.size} produk terpilih`;
        get('exportClearProducts').disabled = selected.size === 0;
        get('exportSelectVisible').checked = visible.length > 0 && visible.every(item => selected.has(item.id));
    }
    function modeChanged() {
        const weekly = !isMonthly();
        for (const [id, enabled] of [['exportProductMode', weekly && mode() === 'products'],
            ['exportProductList', weekly && !pasted()], ['exportProductPaste', weekly && pasted()]]) {
            get(id).hidden = !enabled;
            get(id).disabled = !enabled;
        }
        const showCv = isSummary() ? summaryUsesCv() : (isMonthly() || mode() === 'cv');
        cv.setEmptyMeansAll(isSummary());
        get('exportCvMode').hidden = !showCv;
        get('exportCvMode').disabled = !showCv;
        get('weeklyPeriodFilters').hidden = !weekly;
        get('weeklyPeriodFilters').disabled = !weekly;
        get('weeklyReportType').hidden = !weekly;
        get('weeklyReportType').disabled = !weekly;
        get('weeklyExportMode').hidden = !weekly;
        get('weeklyExportMode').disabled = !weekly;
        get('monthlyPeriodFilters').hidden = weekly || isSummary();
        get('monthlyPeriodFilters').disabled = weekly || isSummary();
        for (const id of ['summaryPeriodFilters', 'summaryGroupingFilters']) {
            get(id).hidden = !isSummary();
            get(id).disabled = !isSummary();
        }
        get('exportCvTitle').textContent = isMonthly() ? 'CV (opsional)' : 'Berdasarkan CV';
        get('exportCvEmpty').textContent = isSummary()
            ? 'Kosong berarti semua CV, termasuk produk tanpa mapping CV tunggal.'
            : 'CV mengikuti data masing-masing snapshot.';
        if (!showCv) cv.close();
        busyState();
    }
    function busyState() {
        const locked = busy || pending;
        // Share the same state for controls, backdrop dismissal, and native Escape.
        modal.toggleAttribute('data-modal-locked', locked);
        closeButtons.forEach(button => { button.disabled = locked; });
        get('exportInputs').disabled = locked;
        if (locked) { carmaker.close(); cv.close(); family.close(); }
        const monthlyReady = !isMonthly() || (isSummary()
            ? Boolean(summaryStart.value && summaryEnd.value && summaryEnd.value >= summaryStart.value && cvOptionsReady)
            : (year.value !== '' && month.value !== '' && cvOptionsReady));
        submit.disabled = locked || !optionsReady || !monthlyReady || (!isMonthly() && mode() === 'cv' && !cvOptionsReady);
        form.setAttribute('aria-busy', String(locked));
    }
    async function refreshCvOptions() {
        cvController?.abort();
        if (isSummary() && !summaryUsesCv()) {
            cvController = null;
            cv.setOptions([]);
            cv.setDisabled(true);
            cvOptionsReady = true;
            busyState();
            return true;
        }
        cvController = new AbortController();
        const controller = cvController;
        cvOptionsReady = false;
        cv.setDisabled(true);
        busyState();
        try {
            const data = await json(url('cvs'), { signal: controller.signal });
            if (controller !== cvController) return false;
            cv.setOptions(data.data);
            cv.setDisabled(data.data.length === 0);
            get('exportCvEmpty').textContent = data.data.length
                ? (isSummary() ? 'Kosong berarti semua CV; mapping mengikuti snapshot.' : 'CV mengikuti data masing-masing snapshot.')
                : 'Tidak ada CV sesuai filter.';
            cvOptionsReady = true;
            message('');
            busyState();
            return true;
        } catch (error) {
            if (error.name === 'AbortError') return false;
            if (isSummary()) {
                cv.setDisabled(true);
                cvOptionsReady = false;
                busyState();
                throw error;
            }
            if (isMonthly() && controller === cvController) {
                cv.setOptions([]);
                cv.setDisabled(false);
                cvOptionsReady = true;
                get('exportCvEmpty').textContent = 'Daftar CV gagal dimuat; CV tidak dibatasi pada export ini.';
                message(error.message);
                busyState();
                return true;
            }
            throw error;
        }
    }
    async function refreshCarMakers(preferred) {
        carmakerController?.abort();
        carmakerController = new AbortController();
        const controller = carmakerController;
        carmaker.setDisabled(true);
        try {
            const data = await json(url('carmakers'), { signal: controller.signal });
            if (controller !== carmakerController) return false;
            carmaker.setOptions(data.data, preferred);
            carmaker.setDisabled(data.data.length === 0);
            return true;
        } catch (error) {
            if (error.name !== 'AbortError') message(error.message);
            return false;
        }
    }
    function replaceSelectOptions(select, placeholder, items, preferred) {
        select.replaceChildren(new Option(placeholder, ''), ...items.map(item => new Option(item.label, item.id)));
        const selected = String(preferred ?? '');
        select.value = items.some(item => String(item.id) === selected) ? selected : '';
    }
    function clearMonthlyDependents() {
        month.replaceChildren(new Option('Pilih bulan', ''));
        month.disabled = true;
        clearMonthlyChoices();
    }
    function clearMonthlyChoices() {
        family.setOptions([]);
        family.setDisabled(true);
        cv.setOptions([]);
        cv.setDisabled(true);
        cvOptionsReady = true;
    }
    async function refreshMonthlyFamilies(controller) {
        family.setDisabled(true);
        cv.setDisabled(true);
        cvOptionsReady = false;
        busyState();
        try {
            const data = await json(url('families'), { signal: controller.signal });
            if (controller !== scopeController) return false;
            family.setOptions(data.data);
            family.setDisabled(data.data.length === 0);
            if (!await refreshCvOptions() || controller !== scopeController) return false;
            return true;
        } catch (error) {
            if (error.name === 'AbortError') return false;
            if (controller !== scopeController) return false;
            if (isSummary()) {
                family.setDisabled(true);
                cv.setDisabled(true);
                cvOptionsReady = false;
                message(error.message);
                busyState();
                return false;
            }
            family.setOptions([]);
            family.setDisabled(false);
            cv.setOptions([]);
            cv.setDisabled(false);
            cvOptionsReady = true;
            get('exportCvEmpty').textContent = 'Daftar filter gagal dimuat; Family dan CV tidak dibatasi pada export ini.';
            message(error.message);
            busyState();
            return true;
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
        const result = await json(url('periods'), { signal: controller.signal });
        if (controller !== scopeController) return false;
        const formatter = new Intl.DateTimeFormat('id-ID', { month: 'long', year: 'numeric', timeZone: 'UTC' });
        const range = summaryRangeOptions(result.data, previousStart, previousEnd);
        summaryPeriods = range.options.map(item => ({ ...item, label: formatter.format(new Date(item.id + '-01T00:00:00Z')) }));
        replaceSelectOptions(summaryStart, 'Pilih bulan awal', summaryPeriods, range.start);
        summaryStart.disabled = summaryPeriods.length === 0;
        selectSummaryEnd(range.end);
        if (!summaryStart.value || !summaryEnd.value) {
            clearMonthlyChoices();
            message('Tidak ada bulan TIME CHART sesuai CarMaker dan CarLane.');
            return false;
        }
        return refreshMonthlyFamilies(controller);
    }
    async function summarySelectionChanged() {
        scopeController?.abort(); cvController?.abort(); productController?.abort();
        scopeController = new AbortController();
        const controller = scopeController;
        optionsReady = false;
        busyState();
        if (!summaryStart.value || !summaryEnd.value) return;
        const ready = await refreshMonthlyFamilies(controller);
        if (controller === scopeController) {
            optionsReady = ready;
            busyState();
        }
    }
    async function refreshMonthlyMonths(controller, preferredMonth = month.value) {
        if (!year.value) {
            clearMonthlyDependents();
            return;
        }
        month.disabled = true;
        family.setDisabled(true);
        cv.setDisabled(true);
        try {
            const data = await json(url('months'), { signal: controller.signal });
            if (controller !== scopeController) return;
            const monthFormatter = new Intl.DateTimeFormat('id-ID', { month: 'long', timeZone: 'UTC' });
            const localizedMonths = data.data.map(item => ({
                ...item,
                label: monthFormatter.format(new Date(Date.UTC(2020, Number(item.id) - 1, 1))),
            }));
            replaceSelectOptions(month, 'Pilih bulan', localizedMonths, preferredMonth);
            month.disabled = data.data.length === 0;
            if (!month.value) {
                family.setOptions([]);
                cv.setOptions([]);
                family.setDisabled(true);
                cv.setDisabled(true);
                cvOptionsReady = true;
                busyState();
                return;
            }
            await refreshMonthlyFamilies(controller);
        } catch (error) {
            if (error.name === 'AbortError') return;
            if (controller !== scopeController) return;
            month.replaceChildren(new Option('Pilih bulan', ''));
            month.disabled = true;
            family.setOptions([]);
            family.setDisabled(false);
            cv.setOptions([]);
            cv.setDisabled(false);
            cvOptionsReady = true;
            get('exportCvEmpty').textContent = 'Daftar filter gagal dimuat.';
            message(error.message);
            busyState();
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
        productController?.abort();
        productController = new AbortController();
        const controller = productController;
        visible = []; nextCursor = null; renderProducts();
        get('exportProductState').textContent = 'Memuat produk...';
        try {
            const data = await json(url('products', cursors.at(-1)), { signal: controller.signal });
            if (controller !== productController) return;
            visible = data.data; nextCursor = data.next;
            renderProducts();
        } catch (error) {
            if (error.name !== 'AbortError') get('exportProductState').textContent = error.message;
        }
    }
    async function scopeChanged(loadModels = true) {
        scopeController?.abort(); productController?.abort();
        cvController?.abort();
        scopeController = new AbortController();
        const controller = scopeController;
        optionsReady = false; cv.setDisabled(true); family.setDisabled(true); busyState();
        selected.clear(); cursors = [null];
        if (isMonthly()) {
            const preferredYear = year.value;
            const preferredMonth = month.value;
            try {
                if (loadModels) {
                    model.disabled = true;
                    get('exportModelTypeStatus').textContent = 'Memuat model...';
                    const modelData = await json(url('models'), { signal: controller.signal });
                    if (controller !== scopeController) return;
                    const preferredModel = model.value || 'all';
                    model.replaceChildren(new Option('Semua CarLane', 'all'), ...modelData.data.map(item => new Option(item.label, item.id)));
                    model.value = [...model.options].some(option => option.value === preferredModel) ? preferredModel : 'all';
                    model.disabled = false;
                    get('exportModelTypeStatus').textContent = `${modelData.data.length} CarLane tersedia.`;
                }
                if (isSummary()) {
                    const ready = await refreshSummaryPeriods(controller);
                    if (controller === scopeController) {
                        optionsReady = ready;
                        busyState();
                    }
                    return;
                }
                const yearData = await json(url('years'), { signal: controller.signal });
                if (controller !== scopeController) return;
                replaceSelectOptions(year, 'Pilih tahun', yearData.data, preferredYear);
                year.disabled = yearData.data.length === 0;
                if (year.value) {
                    await refreshMonthlyMonths(controller, preferredMonth);
                } else {
                    clearMonthlyDependents();
                }
                if (controller !== scopeController) return;
                optionsReady = true;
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
                clearMonthlyDependents();
                family.setDisabled(false);
                cv.setDisabled(false);
                cvOptionsReady = true;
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
        if (!end.checkValidity()) return;
        try {
            if (loadModels) {
                model.disabled = true;
                get('exportModelTypeStatus').textContent = 'Memuat model...';
                const data = await json(url('models'), { signal: controller.signal });
                if (controller !== scopeController) return;
                model.replaceChildren(new Option('Semua CarLane', 'all'), ...data.data.map(v => new Option(v.label, v.id)));
                model.disabled = false;
                get('exportModelTypeStatus').textContent = `${data.data.length} CarLane tersedia.`;
            }
            const familyData = await json(url('families'), { signal: controller.signal });
            if (controller !== scopeController) return;
            family.setOptions(familyData.data);
            if (!await refreshCvOptions() || controller !== scopeController) return;
            await products();
            if (controller !== scopeController) return;
            optionsReady = true;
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
        message(data.status === 'EXPIRED' ? 'File sementara sudah dibersihkan. Silakan export kembali.'
                : data.message || '');
        try {
            if (data.status === 'COMPLETED') download();
        } finally {
            // A terminal report must release the lock even if download setup fails.
            if (terminal) {
                batch = requestKey = null;
                persist();
            }
            busyState();
        }
    }
    async function poll() {
        clearTimeout(pollTimer);
        if (!batch || !modal.open || document.hidden || pollRunning || terminal) return;
        pollRunning = true;
        try { display(await json(`${form.dataset.baseUrl}/${batch}/status`)); }
        catch (error) {
            message(error.message);
            if (![401, 403, 404, 410].includes(error.status) && pending) {
                progressCaption.textContent = 'Status terakhir · mencoba kembali';
            }
            if ([401, 403, 404, 410].includes(error.status)) {
                pending = false; terminal = true; batch = requestKey = null;
                showProgress({ status: 'FAILED' });
                persist(); busyState();
            }
        } finally {
            pollRunning = false;
            if (!terminal) pollTimer = setTimeout(poll, document.hidden ? 15000 : 5000);
        }
    }
    opener.addEventListener('click', async () => {
        if (pending) showProgress({ status: 'PROCESSING', progress_phase: 'restoring' });
        busyState();
        if (!initialized || (isSummary() && !pending)) {
            optionsReady = false;
            busyState();
            const loaded = await refreshCarMakers(initialized ? undefined : getExportContext().carmaker.value);
            if (loaded) {
                initialized = true;
                await scopeChanged();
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
    });
    model.addEventListener('change', () => { scopeChanged(false); });
    [start, end].forEach(input => input.addEventListener('change', () => { scopeChanged(); }));
    year.addEventListener('change', () => {
        if (!initialized || !isMonthly() || isSummary()) return;
        scopeController?.abort(); productController?.abort(); cvController?.abort();
        scopeController = new AbortController();
        const controller = scopeController;
        optionsReady = false;
        busyState();
        refreshMonthlyMonths(controller).then(() => {
            if (scopeController === controller) { optionsReady = true; busyState(); }
        });
    });
    month.addEventListener('change', () => {
        if (!initialized || !isMonthly() || isSummary()) return;
        scopeController?.abort(); productController?.abort(); cvController?.abort();
        scopeController = new AbortController();
        const controller = scopeController;
        optionsReady = false;
        busyState();
        if (!month.value) {
            clearMonthlyChoices();
            optionsReady = true;
            busyState();
            return;
        }
        refreshMonthlyFamilies(controller).then(ready => {
            if (ready && scopeController === controller) { optionsReady = true; busyState(); }
        });
    });
    summaryStart.addEventListener('change', () => {
        selectSummaryEnd(summaryEnd.value);
        summarySelectionChanged();
    });
    summaryEnd.addEventListener('change', summarySelectionChanged);
    summaryGrouping.addEventListener('change', () => {
        cv.setOptions([]);
        modeChanged();
        summarySelectionChanged();
    });
    form.addEventListener('change', event => {
        if (event.target.matches('[name="report_period"]')) {
            optionsReady = false;
            if (isSummary() || previousReportPeriod === 'monthly_summary') cv.setOptions([]);
            previousReportPeriod = reportPeriod();
            modeChanged();
            if (initialized) {
                carmakerController?.abort(); scopeController?.abort(); productController?.abort(); cvController?.abort();
                refreshCarMakers().then(loaded => { if (loaded) scopeChanged(); });
            }
        }
        if (event.target.matches('[name="export_mode"], [name="product_selection"]')) modeChanged();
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
    function download() {
        if (!batch) return;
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
        downloadForm.action = `${form.dataset.baseUrl}/${batch}/download`;
        downloadForm.target = downloadFrame.name;
        const token = document.createElement('input');
        token.type = 'hidden'; token.name = '_token'; token.value = form.querySelector('[name="_token"]').value;
        downloadForm.append(token);
        document.body.append(downloadForm);
        downloadForm.submit();
        downloadForm.remove();
        progressCaption.textContent = 'Export Selesai';
        message('');
    }
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || pending || !optionsReady || !form.reportValidity()) return;
        if (!isMonthly() && mode() === 'cv' && cv.ids().length === 0) { message('Pilih minimal satu CV.'); cv.open(); return; }
        const payload = isSummary()
            ? { report_period: 'monthly_summary', report_type: 'MONTHLY_SUMMARY',
                start_period: summaryStart.value, end_period: summaryEnd.value,
                summary_grouping: summaryGrouping.value, customer_ids: carmakerIds(), model_ids: modelIds(),
                families: family.ids(), cv_ids: summaryUsesCv() ? cv.ids() : [] }
            : isMonthly()
            ? { report_period: 'monthly', report_type: 'MONTHLY', time_chart_year: Number(year.value),
                time_chart_month: Number(month.value), customer_ids: carmakerIds(), model_ids: modelIds(),
                families: family.ids(), cv_ids: cv.ids() }
            : { report_period: 'weekly', customer_ids: carmakerIds(), model_ids: modelIds(),
                start_date: start.value, end_date: end.value, families: family.ids(), mode: mode(),
                report_type: get('exportReportType').value };
        if (!isMonthly() && mode() === 'products') payload.product_nos = pasted() ? codes : [...selected];
        if (!isMonthly() && mode() === 'cv') payload.cv_ids = cv.ids();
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
        if (!pending) hideProgress();
    });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
}
