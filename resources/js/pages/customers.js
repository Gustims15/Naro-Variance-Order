export function initCustomersPage() {
    const page = document.getElementById('customersPage');

    if (!page) {
        return;
    }

    const addButton = document.getElementById('addCustomerButton');

    const formModal = document.getElementById('customerFormModal');
    const form = document.getElementById('customerForm');
    const formTitle = document.getElementById('customerFormTitle');
    const formMethod = document.getElementById('customerFormMethod');
    const nameInput = document.getElementById('customerName');
    const statusInput = document.getElementById('customerStatus');

    const nameError = document.getElementById('customerNameError');
    const statusError = document.getElementById('customerStatusError');

    const statusModal = document.getElementById('customerStatusModal');
    const statusForm = document.getElementById('customerStatusForm');
    const nextStatus = document.getElementById('customerNextStatus');
    const statusMessage = document.getElementById('customerStatusMessage');
    const confirmStatus = document.getElementById('customerConfirmStatus');

    if (
        !formModal || !form || !formTitle ||
        !formMethod || !nameInput || !statusInput ||
        !statusModal || !statusForm || !nextStatus ||
        !statusMessage || !confirmStatus
    ) {
        return;
    }

    function clearFieldError(input, error) {
        input.classList.remove('customer-input-invalid');
        input.setAttribute('aria-invalid', 'false');

        if (error) {
            error.textContent = '';
            error.hidden = true;
        }
    }

    function clearValidationErrors() {
        clearFieldError(nameInput, nameError);
        clearFieldError(statusInput, statusError);
    }

    nameInput.addEventListener('input', () => {
        clearFieldError(nameInput, nameError);
    });

    statusInput.addEventListener('change', () => {
        clearFieldError(statusInput, statusError);
    });

    function openCustomerModal() {
        if (!formModal.open) {
            formModal.showModal();
        }

        if (nameInput.getAttribute('aria-invalid') === 'true') {
            nameInput.focus();
        } else if (
            statusInput.getAttribute('aria-invalid') === 'true'
        ) {
            statusInput.focus();
        } else {
            nameInput.focus();
        }
    }

    addButton?.addEventListener('click', () => {
        form.reset();
        clearValidationErrors();

        formTitle.textContent = 'Tambah Customer';
        form.action = form.dataset.storeUrl;

        formMethod.disabled = true;

        nameInput.value = '';
        statusInput.value = 'active';

        openCustomerModal();
    });

    page.addEventListener('click', (event) => {
        const editButton = event.target.closest(
            '[data-edit-customer]'
        );

        const statusButton = event.target.closest(
            '[data-toggle-customer]'
        );

        if (editButton) {
            form.reset();
            clearValidationErrors();

            formTitle.textContent = 'Edit Customer';
            form.action = editButton.dataset.updateUrl;

            formMethod.value = 'PUT';
            formMethod.disabled = false;

            nameInput.value = editButton.dataset.customerName;
            statusInput.value = editButton.dataset.customerStatus;

            openCustomerModal();

            return;
        }

        if (statusButton) {
            const customerName = statusButton.dataset.customerName;
            const targetStatus = statusButton.dataset.nextStatus;

            const action = targetStatus === 'active'
                ? 'mengaktifkan'
                : 'menonaktifkan';

            statusForm.action = statusButton.dataset.statusUrl;
            nextStatus.value = targetStatus;

            statusMessage.textContent =
                `Apakah Anda yakin ingin ${action} Customer "${customerName}"?`;

            confirmStatus.disabled = false;

            if (!statusModal.open) {
                statusModal.showModal();
            }
        }
    });

    function protectSubmission(targetForm) {
        const submit = targetForm.querySelector(
            'button[type="submit"]'
        );

        if (!submit) {
            return;
        }

        const originalLabel = submit.textContent;

        targetForm.addEventListener('submit', (event) => {
            if (submit.disabled) {
                event.preventDefault();
                return;
            }

            submit.disabled = true;
            submit.textContent = 'Memproses...';

            targetForm.setAttribute('aria-busy', 'true');
        });

        window.addEventListener('pageshow', () => {
            submit.disabled = targetForm === statusForm
                && !statusModal.open;

            submit.textContent = originalLabel;

            targetForm.removeAttribute('aria-busy');
        });
    }

    protectSubmission(form);
    protectSubmission(statusForm);

    function recoverValidationModal() {
        const recoveryMode = form.dataset.recoveryMode;

        if (recoveryMode === 'create') {
            formTitle.textContent = 'Tambah Customer';
            form.action = form.dataset.storeUrl;

            formMethod.disabled = true;

            openCustomerModal();

        } else if (recoveryMode === 'edit') {
            const customerId = form.dataset.recoveryCustomerId;
            const updateUrl = form.dataset.recoveryUpdateUrl;

            if (!customerId || !updateUrl) {
                return;
            }

            formTitle.textContent = 'Edit Customer';
            form.action = updateUrl;

            formMethod.value = 'PUT';
            formMethod.disabled = false;

            openCustomerModal();
        }

        // Recovery hanya dijalankan satu kali.
        form.dataset.recoveryMode = '';
    }

    recoverValidationModal();
}
