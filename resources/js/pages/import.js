import { initDashboardExport } from './dashboard-export';

export function initImportPage() {

    const page = document.getElementById('importPage');

    if (!page) return;

    const form = document.getElementById('importForm');

    if (!form) return;

    const file = form.querySelector('#importFile');
    const information = form.querySelector('#importFileInformation');
    const status = form.querySelector('#importMessage');
    const errorMessage = form.querySelector('#importFileError');
    const actualDate = form.querySelector('#actualDate');
    const worksheetTotal = form.querySelector('#importWorksheetCount');
    const modelTypeTotal = form.querySelector('#importModelTypeCount');
    const uniqueProductTotal = form.querySelector('#importUniqueProductCount');

    const exportCustomerTemplate = page.querySelector(
        '#importExportCustomerOptions'
    );

    const exportCustomerOptions =
        document.createElement('select');

    exportCustomerOptions.appendChild(
        exportCustomerTemplate.content.cloneNode(true)
    );

    initDashboardExport(page, () => ({

        customer: {
            select: exportCustomerOptions,
            value: 'all'
        },

        modelType: {
            value: 'all'
        },

        period: {
            select: null,
            value: ''
        }

    }));

    function renderExcelResult({

        worksheetCount,
        modelTypeCount,
        uniqueProductCount,
        actualDates = [],
        message = '',
        error = '',

    } = {}) {

        worksheetTotal.textContent =
            worksheetCount ?? '—';

        modelTypeTotal.textContent =
            modelTypeCount ?? '—';

        uniqueProductTotal.textContent =
            uniqueProductCount ?? '—';

        status.textContent = message;
        errorMessage.textContent = error;

        actualDate.options.length = 1;
        actualDate.value = '';

        actualDates.forEach(date => {

            actualDate.add(
                new Option(date, date)
            );

        });

        actualDate.disabled =
            actualDates.length === 0;
    }

    function updateFileInformation() {

        const selected = file.files[0];

        information.hidden = !selected;

        file.setCustomValidity('');

        if (!selected) {

            renderExcelResult();

            return;
        }

        if (!/\.(xls|xlsx|xlsm)$/i.test(selected.name)) {

            const error =
                'Pilih file Excel (.xls, .xlsx, .xlsm).';

            renderExcelResult({ error });

            file.setCustomValidity(error);

            file.reportValidity();

            return;
        }

        renderExcelResult({

            message:
                'Pembacaan isi file Excel belum tersedia.'

        });
    }

    form.addEventListener('submit', event => {

        event.preventDefault();

    });

    file.addEventListener(
        'change',
        updateFileInformation
    );

    updateFileInformation();
}
