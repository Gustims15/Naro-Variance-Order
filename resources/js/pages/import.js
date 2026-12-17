import { initDashboardExport } from './dashboard-export';

const ALLOWED_EXTENSIONS = /\.(xlsx|xls|xlsm)$/i;

function formatFileSize(bytes) {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1048576) return `${(bytes / 1024).toLocaleString('id-ID', { maximumFractionDigits: 1 })} KB`;
    return `${(bytes / 1048576).toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} MB`;
}

export function initImportPage() {
    const page = document.getElementById('importPage');
    if (!page) return;

    const exportCarMakerOptions = document.createElement('select');
    exportCarMakerOptions.appendChild(page.querySelector('#importExportCarMakerOptions').content.cloneNode(true));
    initDashboardExport(page, () => ({
        carmaker: { select: exportCarMakerOptions, value: 'all' },
        modelType: { value: 'all' },
        period: { select: null, value: '' }
    }));

    const form = page.querySelector('#importForm');
    const carmakerSelect = form.elements.customer_id;
    const dateInput = form.elements.snapshot_date;
    const fileInput = form.elements.file;
    const dropzone = page.querySelector('#importDropzone');
    const emptyZone = page.querySelector('#importDropzoneEmpty');
    const selectedZone = page.querySelector('#importSelectedFile');
    const selectedName = page.querySelector('#importSelectedName');
    const selectedSize = page.querySelector('#importSelectedSize');
    const chooseBtn = page.querySelector('#importChooseButton');
    const replaceBtn = page.querySelector('#importReplaceButton');
    const removeBtn = page.querySelector('#importRemoveButton');
    const validateBtn = page.querySelector('#importValidateButton');
    const messageEl = page.querySelector('#importMessage');
    const maxBytes = Number(fileInput.dataset.maxBytes || 8 * 1024 * 1024);
    const maxLabel = fileInput.dataset.maxLabel || '8,0';

    let isSubmitting = false;

    function setMessage(text, isError = false) {
        messageEl.textContent = text;
        if (isError) {
            messageEl.dataset.state = 'error';
            messageEl.setAttribute('role', 'alert');
        } else {
            delete messageEl.dataset.state;
            messageEl.setAttribute('role', 'status');
        }
    }

    function clearFileInput() {
        try {
            const dt = new DataTransfer();
            fileInput.files = dt.files;
        } catch {
            fileInput.value = '';
        }
        if (fileInput.files && fileInput.files.length > 0) {
            fileInput.value = '';
        }
    }

    function validateSelectedFile(file) {
        if (!file) return null;
        if (!ALLOWED_EXTENSIONS.test(file.name)) {
            return 'Format file tidak didukung. Gunakan file .xlsx, .xls, atau .xlsm.';
        }
        if (file.size <= 0) {
            return 'File Excel kosong atau tidak dapat dibaca.';
        }
        if (file.size > maxBytes) {
            return `Ukuran file melebihi batas maksimal ${maxLabel} MiB.`;
        }
        return null;
    }

    function renderSelectedFile() {
        const file = fileInput.files?.[0] ?? null;
        const error = validateSelectedFile(file);

        if (file && error) {
            clearFileInput();
            fileInput.setCustomValidity(error);
            emptyZone.hidden = false;
            selectedZone.hidden = true;
            selectedName.textContent = '';
            selectedSize.textContent = '';
            setMessage(error, true);
        } else if (file) {
            fileInput.setCustomValidity('');
            emptyZone.hidden = true;
            selectedZone.hidden = false;
            selectedName.textContent = file.name;
            selectedSize.textContent = formatFileSize(file.size);
            if (messageEl.dataset.state === 'error') {
                setMessage('');
            }
        } else {
            fileInput.setCustomValidity('');
            emptyZone.hidden = false;
            selectedZone.hidden = true;
            selectedName.textContent = '';
            selectedSize.textContent = '';
        }

        syncSubmitState();
    }

    function syncSubmitState() {
        const file = fileInput.files?.[0] ?? null;
        const validFile = file !== null && validateSelectedFile(file) === null;
        const ready = !isSubmitting
            && !carmakerSelect.disabled
            && carmakerSelect.value !== ''
            && dateInput.value !== ''
            && validFile;

        validateBtn.disabled = !ready;
    }

    function assignDroppedFile(files) {
        if (!files || files.length === 0) return;
        if (files.length > 1) {
            setMessage('Pilih satu file Excel saja.', true);
            return;
        }

        const file = files[0];
        const error = validateSelectedFile(file);
        if (error) {
            clearFileInput();
            renderSelectedFile();
            setMessage(error, true);
            return;
        }

        const dt = new DataTransfer();
        dt.items.add(file);
        fileInput.files = dt.files;
        renderSelectedFile();
    }

    carmakerSelect.addEventListener('change', syncSubmitState);
    dateInput.addEventListener('input', syncSubmitState);
    dateInput.addEventListener('change', syncSubmitState);
    fileInput.addEventListener('change', renderSelectedFile);

    chooseBtn.addEventListener('click', event => {
        event.stopPropagation();
        if (!isSubmitting) fileInput.click();
    });

    emptyZone.addEventListener('click', () => {
        if (!isSubmitting) fileInput.click();
    });

    replaceBtn.addEventListener('click', () => {
        if (!isSubmitting) fileInput.click();
    });

    removeBtn.addEventListener('click', () => {
        if (isSubmitting) return;
        clearFileInput();
        setMessage('');
        renderSelectedFile();
    });

    let dragDepth = 0;

    dropzone.addEventListener('dragenter', event => {
        event.preventDefault();
        dragDepth += 1;
        dropzone.classList.add('is-dragover');
    });

    dropzone.addEventListener('dragover', event => {
        event.preventDefault();
        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = 'copy';
        }
        dropzone.classList.add('is-dragover');
    });

    dropzone.addEventListener('dragleave', event => {
        event.preventDefault();
        dragDepth = Math.max(0, dragDepth - 1);
        if (dragDepth === 0) {
            dropzone.classList.remove('is-dragover');
        }
    });

    dropzone.addEventListener('drop', event => {
        event.preventDefault();
        dragDepth = 0;
        dropzone.classList.remove('is-dragover');
        if (isSubmitting) return;
        assignDroppedFile(event.dataTransfer?.files);
    });

    form.addEventListener('submit', event => {
        if (isSubmitting || !form.checkValidity()) {
            event.preventDefault();
            syncSubmitState();
            return;
        }
        isSubmitting = true;
        validateBtn.disabled = true;
        validateBtn.textContent = 'Memvalidasi…';
        form.setAttribute('aria-busy', 'true');
        setMessage('Membaca dan memvalidasi workbook…');
    });

    window.addEventListener('pageshow', () => {
        isSubmitting = false;
        validateBtn.textContent = 'Validasi File';
        form.removeAttribute('aria-busy');
        setMessage('');
        renderSelectedFile();
    });

    renderSelectedFile();

    const review = page.querySelector('#orderImportReview');
    if (review) {
        review.showModal();
        if (window.location.hash === '#actualDate') {
            review.querySelector('#actualDate')?.focus();
        }
        review.addEventListener('close', () => {
            const currentUrl = new URL(window.location.href);
            if (currentUrl.searchParams.has('batch') || currentUrl.searchParams.has('validation')) {
                currentUrl.searchParams.delete('batch');
                currentUrl.searchParams.delete('validation');
                window.history.replaceState(window.history.state, '', currentUrl.toString());
            }
        });

        const confirmForm = review.querySelector('#importConfirmForm');
        const saveBtn = confirmForm?.querySelector('button[type="submit"]');
        if (confirmForm && saveBtn) {
            let confirming = false;
            confirmForm.addEventListener('submit', event => {
                if (confirming || saveBtn.disabled || !confirmForm.checkValidity()) {
                    event.preventDefault();
                    return;
                }
                confirming = true;
                saveBtn.disabled = true;
                saveBtn.textContent = 'Menyimpan…';
                confirmForm.setAttribute('aria-busy', 'true');
            });
        }
    }

    const deleteModal = page.querySelector('#deleteImportModal');
    const deleteForm = page.querySelector('#deleteImportForm');
    const deleteMessage = page.querySelector('#deleteImportMessage');
    const deleteFileName = page.querySelector('#deleteImportFileName');
    const deleteCarMakerName = page.querySelector('#deleteImportCarMakerName');
    const deleteSnapshotDate = page.querySelector('#deleteImportSnapshotDate');
    const deleteConfirmBtn = page.querySelector('#deleteImportConfirmBtn');

    if (deleteModal && deleteForm) {
        let deleting = false;
        page.addEventListener('click', event => {
            const trigger = event.target.closest('[data-delete-import]');
            if (!trigger) return;
            trigger.closest('[popover]')?.hidePopover();
            deleteForm.action = trigger.dataset.deleteUrl;
            deleteFileName.textContent = trigger.dataset.deleteFile || '—';
            deleteCarMakerName.textContent = trigger.dataset.deleteCarmaker || '—';
            deleteSnapshotDate.textContent = trigger.dataset.deleteDate || '—';
            deleteMessage.textContent = trigger.dataset.deleteCompleted === '1'
                ? 'Apakah Anda yakin ingin menghapus data impor ini? Data order tidak akan digunakan lagi dalam perhitungan dan laporan sistem.'
                : 'Apakah Anda yakin ingin menghapus data impor ini?';
            deleting = false;
            deleteConfirmBtn.disabled = false;
            deleteConfirmBtn.textContent = 'Hapus';
            if (!deleteModal.open) deleteModal.showModal();
        });

        deleteForm.addEventListener('submit', event => {
            if (deleting) {
                event.preventDefault();
                return;
            }
            deleting = true;
            deleteConfirmBtn.disabled = true;
            deleteConfirmBtn.textContent = 'Menghapus…';
        });
    }

    const statusNodes = Array.from(page.querySelectorAll('[data-import-status]'));
    if (statusNodes.length > 0) {
        const pollDelay = 1000;
        const retryDelay = 3000;
        const poll = async () => {
            let needsMorePolling = false;
            let nextDelay = pollDelay;
            for (const node of statusNodes) {
                const url = node.dataset.importStatus;
                if (!url) continue;
                try {
                    const response = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' });
                    if (!response.ok) {
                        needsMorePolling = true;
                        nextDelay = retryDelay;
                        continue;
                    }
                    const current = await response.json();
                    if (current.label) node.textContent = current.label;
                    if (current.status) node.dataset.status = current.status;
                    if (['completed', 'failed', 'cancelled', 'expired', 'deleted'].includes(current.status)) {
                        window.location.reload();
                        return;
                    }
                    needsMorePolling = true;
                } catch {
                    needsMorePolling = true;
                    nextDelay = retryDelay;
                }
            }
            if (needsMorePolling) {
                window.setTimeout(poll, nextDelay);
            }
        };
        window.setTimeout(poll, pollDelay);
    }
}
