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

    function updateFileInformation() {

        const selected = file.files[0];

        information.hidden = !selected;

        file.setCustomValidity('');
        status.textContent = '';
        errorMessage.textContent = '';

        if (!selected) {


            return;
        }

        if (!/\.(xls|xlsx|xlsm)$/i.test(selected.name)) {

            const error =
                'Pilih file Excel (.xls, .xlsx, .xlsm).';

            errorMessage.textContent = error;

            file.setCustomValidity(error);

            file.reportValidity();

            return;
        }

        status.textContent = 'Pembacaan isi file Excel belum tersedia.';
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
