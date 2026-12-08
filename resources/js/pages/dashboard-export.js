import { createCarModelLoader } from '../components/car-model-loader';

const previewPageSize = 50;

function renderCodes(list, codes) {
    list.replaceChildren(...codes.map(code => {
        const item = document.createElement('li');
        item.textContent = code;
        return item;
    }));
    list.hidden = codes.length === 0;
}

function initPastedProducts(get, onChange) {
    const input = get('exportProductInput');
    const reset = get('exportResetPaste');
    const previous = get('exportParsedPrevious');
    const next = get('exportParsedNext');
    let codes = [];
    let page = 0;

    function renderPage() {
        const start = page * previewPageSize;
        const end = Math.min(start + previewPageSize, codes.length);
        renderCodes(get('exportParsedCodes'), codes.slice(start, end));
        get('exportParsedPagination').hidden = codes.length <= previewPageSize;
        get('exportParsedRange').textContent = `${start + 1}–${end} dari ${codes.length} kode`;
        previous.disabled = page === 0;
        next.disabled = end === codes.length;
    }

    function parse() {
        const entries = input.value.split(/[\n\r\t,;]+/).map(code => code.trim()).filter(Boolean);
        codes = [...new Set(entries)];
        get('exportPasteCounts').textContent = `Total input ${entries.length} · Product No unik ${codes.length} · Duplikasi ${entries.length - codes.length}`;
        reset.disabled = input.value === '';
        page = 0;
        renderPage();
        onChange();
    }

    input.addEventListener('input', parse);
    reset.addEventListener('click', () => {
        input.value = '';
        parse();
        input.focus();
    });
    previous.addEventListener('click', () => { page--; renderPage(); });
    next.addEventListener('click', () => { page++; renderPage(); });

    return { parse, codes: () => codes };
}

export function initDashboardExport(page, getExportContext) {

    const form = page.querySelector('#dashboardExportForm');
    const get = id => form.querySelector(`#${id}`);

    const modal = page.querySelector('#exportModal');
    const customer = get('exportCustomer');
    const model = get('exportModelType');
    const modelStatus = get('exportModelTypeStatus');
    const period = get('exportPeriod');
    const start = get('exportStartDate');
    const end = get('exportEndDate');

    let periodLabel = '';

    const selectedLabel = select =>
        select.selectedOptions[0]?.textContent.trim() ?? '';

    const activeMode = () =>
        form.elements.export_mode.value;

    const usesPaste = () =>
        form.elements.product_selection.value === 'paste';

    const pasted = initPastedProducts(
        get,
        renderSummary
    );

    const productSearch = get('exportProductSearch');
    const productStatus = get('exportProductState');

    function updateProductStatus() {
        productStatus.textContent = productSearch.value.trim()
            ? 'Hasil pencarian belum tersedia.'
            : 'Sumber data produk belum terhubung.';
    }

    productSearch.addEventListener('input', updateProductStatus);

    const modelLoader = createCarModelLoader({
        select: model,
        status: modelStatus,

        onStateChange(state) {

            if ([
                'ready',
                'empty',
                'warning'
            ].includes(state)) {

                updateContext();

            } else {

                renderSummary();

            }
        }
    });

    function renderSummary() {

        const mode = form.querySelector(
            '[name="export_mode"]:checked'
        );

        get('exportSummaryCustomer').textContent =
            selectedLabel(customer);

        const modelState = modelLoader.getState();

        get('exportSummaryModel').textContent =
            modelState === 'loading'
                ? 'Memuat Model Type...'
                : modelState === 'error'
                    ? 'Model Type tidak tersedia'
                    : selectedLabel(model);

        get('exportSummaryPeriod').textContent =
            start.value || end.value
                ? `${start.value || '—'} s.d. ${end.value || '—'}`
                : periodLabel || 'Belum dipilih';

        get('exportSummaryMode').textContent =
            mode.labels[0].textContent.trim();

        get('exportSummaryCodes').textContent =
            mode.value === 'products' && usesPaste()
                ? pasted.codes().length
                : '0';
    }

    function updateMode() {

        const mode = activeMode();
        const paste = usesPaste();

        for (const [id, enabled] of [
            ['exportProductMode', mode === 'products'],
            ['exportProductList', !paste],
            ['exportProductPaste', paste],
            ['exportCvMode', mode === 'cv'],
        ]) {

            const panel = get(id);

            panel.hidden = !enabled;
            panel.disabled = !enabled;
        }

        renderSummary();
    }

    function updateContext() {

        const manualDates = Boolean(
            start.value || end.value
        );

        end.min = start.value;

        end.setCustomValidity(
            start.value &&
            end.value &&
            end.value < start.value
                ? 'Periode akhir tidak boleh sebelum periode awal.'
                : ''
        );

        period.disabled =
            manualDates || !period.value;

        start.required =
            end.required =
                period.disabled;

        get('exportPeriodContext').textContent =
            period.disabled
                ? 'Tentukan tanggal awal dan akhir.'
                : `Periode Dashboard: ${periodLabel}. Isi tanggal untuk mengganti periode.`;

        if ([
            'ready',
            'empty',
            'warning'
        ].includes(modelLoader.getState())) {

            updateProductStatus();
        }

        renderSummary();
    }

    page.closest('.app-wrapper')
    .querySelector('[data-open-modal="exportModal"]')
    .addEventListener('click', () => {

        const context = getExportContext();

        form.reset();

            customer.replaceChildren(
                ...Array.from(
                    context.customer.select.options,
                    option => option.cloneNode(true)
                )
            );

            customer.value =
                context.customer.value;

            if (!customer.value) {
                customer.value = 'all';
            }

            period.value =
                context.period.value;

            periodLabel = Array.from(
                context.period.select?.options ?? []
            ).find(option =>
                option.value &&
                option.value === period.value
            )?.textContent.trim() ?? '';

            modelLoader.load(
                customer.value,
                context.modelType.value
            );

            pasted.parse();

            updateContext();
            updateMode();

        });

    form.addEventListener('change', event => {

        if (event.target.matches(
            '[name="export_mode"], [name="product_selection"]'
        )) {

            updateMode();
        }

    });

    customer.addEventListener('change', () => {

        modelLoader.load(
            customer.value,
            'all'
        );

    });

    [
        model,
        start,
        end
    ].forEach(field => {

        field.addEventListener(
            'change',
            updateContext
        );

    });

    modal.addEventListener('close', () => {

        if (modal.open) return;

        modelLoader.cancel();

    });

    form.addEventListener('submit', event => {

        event.preventDefault();

    });


}
