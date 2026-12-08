export function initMasterCvPage() {
    const page = document.getElementById('masterCvPage');
    if (!page) return;

    const manual = page.querySelector('#manualCvModal');
    if (manual) {
        const form = manual.querySelector('form');
        const operation = form.elements.operation;
        const product = form.elements.product_no;
        const cv = form.elements.cv;
        const reason = form.elements.reason;
        const labels = {
            create: 'Tambah Mapping CV',
            update: 'Edit Mapping CV',
            CORRECTION: 'Koreksi Mapping CV',
            DEACTIVATION: 'Nonaktifkan Mapping CV',
            reactivate: 'Aktifkan Kembali Mapping CV',
        };

        function configure() {
            const deactivate = operation.value === 'DEACTIVATION';
            const correction = operation.value === 'CORRECTION';
            manual.querySelector('#manualCvTitle').textContent = labels[operation.value] ?? 'Mapping CV';
            product.readOnly = operation.value !== 'create';
            form.querySelector('[data-cv-code-field]').hidden = deactivate;
            cv.disabled = deactivate;
            cv.required = !deactivate;
            reason.required = deactivate || correction;
        }

        page.querySelectorAll('[data-cv-operation]').forEach(button => {
            button.addEventListener('click', () => {
                operation.value = button.dataset.cvOperation;
                form.elements.mapping_id.value = button.dataset.cvMapping ?? '';
                product.value = button.dataset.cvProduct ?? '';
                cv.value = button.dataset.cvCode ?? '';
                reason.value = '';
                configure();
                (product.readOnly ? (cv.disabled ? reason : cv) : product).focus();
            });
        });
        configure();
    }

    const upload = page.querySelector('#cvExcelFile');
    if (upload) {
        upload.addEventListener('change', () => {
            const file = upload.files[0];
            const status = page.querySelector('#cvExcelStatus');
            const valid = !file || (/\.xlsx?$/i.test(file.name) && file.size <= Number(upload.dataset.maxBytes));
            upload.setCustomValidity(valid ? '' : 'Pilih XLSX atau XLS sesuai batas ukuran pada form.');
            status.hidden = !file;
            status.textContent = file
                ? file.name + ' (' + new Intl.NumberFormat('id-ID', { style: 'unit', unit: 'byte' }).format(file.size) + ')'
                : '';
        });
    }

    page.querySelector('dialog[data-cv-reopen]')?.showModal();
    const submissions = new Map();
    window.addEventListener('pageshow', () => {
        submissions.forEach(({ button, label }, form) => {
            form.removeAttribute('aria-busy');
            if (button) {
                button.disabled = false;
                button.textContent = label;
            }
        });
        submissions.clear();
    });
    page.querySelectorAll('[data-cv-submit]').forEach(form => {
        form.addEventListener('submit', event => {
            if (form.getAttribute('aria-busy') === 'true') {
                event.preventDefault();
                return;
            }

            form.setAttribute('aria-busy', 'true');
            const button = event.submitter;
            submissions.set(form, { button, label: button?.textContent });
            if (button) {
                button.disabled = true;
                button.textContent = 'Memproses…';
            }
        });
    });
}

