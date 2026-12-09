export function initCustomersPage() {
    const page = document.getElementById('customersPage');
    if (!page) return;

    const formModal = page.querySelector('#customerFormModal');
    const form = formModal.querySelector('form');
    const title = formModal.querySelector('h2');
    const { name, status, _method: method } = form.elements;
    const confirmModal = page.querySelector('#customerConfirmModal');
    const confirmForm = confirmModal.querySelector('form');
    const confirmSubmit = confirmForm.querySelector('button[type="submit"]');

    function clearError(input) {
        input.classList.remove('customer-input-invalid');
        input.setAttribute('aria-invalid', 'false');
        document.getElementById(input.getAttribute('aria-describedby')).hidden = true;
    }

    name.addEventListener('input', () => clearError(name));
    status.addEventListener('change', () => clearError(status));

    function configureForm(updateUrl) {
        title.textContent = updateUrl ? 'Edit Customer' : 'Tambah Customer';
        form.action = updateUrl || form.dataset.storeUrl;
        method.disabled = !updateUrl;
    }

    page.querySelectorAll('[data-open-modal="customerFormModal"]').forEach(button => {
        button.addEventListener('click', () => {
            configureForm(button.dataset.updateUrl);
            name.value = button.dataset.customerName ?? '';
            status.value = button.dataset.customerStatus ?? 'active';
            clearError(name);
            clearError(status);
        }, { capture: true });
    });

    page.querySelectorAll('[data-open-modal="customerConfirmModal"]').forEach(button => {
        button.addEventListener('click', () => {
            const { confirmUrl, nextStatus, customerName } = button.dataset;
            const deleting = nextStatus === undefined;
            const verb = deleting ? 'menghapus' : (nextStatus === 'active' ? 'mengaktifkan' : 'menonaktifkan');

            confirmForm.action = confirmUrl;
            confirmForm.elements._method.value = deleting ? 'DELETE' : 'PATCH';
            confirmForm.elements.status.disabled = deleting;
            confirmForm.elements.status.value = nextStatus ?? '';
            confirmModal.querySelector('h2').textContent = deleting ? 'Hapus Customer' : 'Ubah Status Customer';
            confirmModal.querySelector('#customerConfirmMessage').textContent =
                `Apakah Anda yakin ingin ${verb} Customer "${customerName}"?`;
            confirmSubmit.textContent = deleting ? 'Hapus' : 'Konfirmasi';
            confirmSubmit.classList.toggle('btn-danger', deleting);
            confirmSubmit.classList.toggle('btn-primary', !deleting);
            confirmSubmit.disabled = false;
        }, { capture: true });
    });

    for (const target of [form, confirmForm]) {
        const submit = target.querySelector('button[type="submit"]');
        let label = submit.textContent;
        target.addEventListener('submit', event => {
            if (submit.disabled) {
                event.preventDefault();
                return;
            }
            label = submit.textContent;
            submit.disabled = true;
            submit.textContent = 'Memproses...';
            target.setAttribute('aria-busy', 'true');
        });
        window.addEventListener('pageshow', event => {
            if (!event.persisted) return;
            submit.disabled = target === confirmForm && !confirmModal.open;
            submit.textContent = label;
            target.removeAttribute('aria-busy');
        });
    }

    if (form.dataset.recoveryMode) {
        configureForm(form.dataset.recoveryUpdateUrl);
        formModal.showModal();
        (form.querySelector('[aria-invalid="true"]') ?? name).focus();
    }
}
