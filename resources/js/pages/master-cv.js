export function initMasterCvPage() {
    const page = document.getElementById('masterCvPage');
    if (!page) return;

    const manual = page.querySelector('#manualCvModal');
    if (manual) {
        const form = manual.querySelector('form');
        const operation = form.elements.operation;
        const product = form.elements.product_no;
        const cv = form.elements.cv;
        const labels = {
            create: 'Tambah Data',
            update: 'Edit Data',
            DEACTIVATION: 'Nonaktifkan Mapping CV',
            reactivate: 'Aktifkan Kembali Mapping CV',
            delete: 'Hapus Data',
        };

        function configure() {
            const closes = operation.value === 'DEACTIVATION' || operation.value === 'delete';
            manual.querySelector('#manualCvTitle').textContent = labels[operation.value] ?? 'Mapping CV';
            product.readOnly = closes || operation.value === 'reactivate';
            form.querySelector('[data-cv-code-field]').hidden = closes;
            cv.disabled = closes;
            cv.required = !closes;
        }

        page.addEventListener('click', event => {
            const button = event.target.closest('[data-cv-operation]');
            if (button) {
                operation.value = button.dataset.cvOperation;
                const row = button.closest('[data-cv-mapping]');
                form.elements.mapping_id.value = row?.dataset.cvMapping ?? '';
                product.value = row?.dataset.cvProduct ?? '';
                cv.value = row?.dataset.cvCode ?? '';
                form.querySelector('[data-cv-fetch-error]').hidden = true;
                configure();
                button.closest('[popover]')?.hidePopover();
                if (!manual.open) manual.showModal();
                (product.readOnly && !cv.disabled ? cv : product).focus();
            }
        });
        configure();
    }

    page.addEventListener('toggle', event => {
        const popover = event.target;
        if (event.newState !== 'open' || !popover.matches('.cv-action-popover')) return;
        const anchor = popover.previousElementSibling.getBoundingClientRect();
        const { width, height } = popover.getBoundingClientRect();
        popover.style.left = Math.max(8, anchor.right - width) + 'px';
        popover.style.top = (anchor.bottom + height + 8 <= window.innerHeight
            ? anchor.bottom + 4 : Math.max(8, anchor.top - height - 4)) + 'px';
    }, true);
    function dismissPopover(event) {
        const open = page.querySelector('.cv-action-popover:popover-open');
        if (open && (!(event.target instanceof Node) || !open.contains(event.target))) open.hidePopover();
    }
    window.addEventListener('resize', dismissPopover);
    window.addEventListener('scroll', dismissPopover, { capture: true, passive: true });

    initCvWorkflow(page, manual);
}

function initCvWorkflow(page, manualModal) {
    const reviewModal = page.querySelector('#cvReviewModal');
    if (!reviewModal) return;

    const uploadModal = page.querySelector('#importCvModal');
    const content = reviewModal.querySelector('[data-cv-review-content]');
    const title = reviewModal.querySelector('h2');
    const uploadForm = uploadModal?.querySelector('form');
    const upload = uploadForm?.elements.file;
    const fileStatus = page.querySelector('#cvExcelStatus');
    const notice = page.querySelector('[data-cv-notice]');
    const listing = page.querySelector('[data-cv-list]');
    let pending = false;

    function showFile() {
        if (!upload) return;
        const file = upload.files[0];
        const valid = !file || (/\.xlsx?$/i.test(file.name) && file.size <= Number(upload.dataset.maxBytes));
        upload.setCustomValidity(valid ? '' : 'Pilih XLSX atau XLS sesuai batas ukuran pada form.');
        fileStatus.closest('.cv-selected-file').hidden = !file;
        fileStatus.textContent = file
            ? file.name + ' (' + new Intl.NumberFormat('id-ID', { style: 'unit', unit: 'byte' }).format(file.size) + ')'
            : '';
    }

    function showError(target, message) {
        target.textContent = message;
        target.hidden = message === '';
    }

    async function request(url, data) {
        const response = await fetch(url, {
            method: data ? 'POST' : 'GET',
            headers: { Accept: 'application/json' },
            body: data,
            cache: 'no-store',
        }).catch(() => { throw new Error('Koneksi terputus. Coba lagi.'); });
        const result = await response.json().catch(() => ({}));
        if ((response.ok && (typeof result.html === 'string' || result.step === 'committed'))
            || (response.status === 409 && result.step === 'preview' && typeof result.html === 'string')) return result;

        const messages = {
            401: 'Sesi berakhir. Masuk kembali untuk melanjutkan.',
            403: 'Anda tidak memiliki akses untuk melanjutkan tindakan ini.',
            404: 'Data atau pratinjau tidak tersedia. Mulai kembali dari daftar.',
            409: 'Pratinjau sudah diproses. Mulai kembali jika diperlukan.',
            410: 'Pratinjau kedaluwarsa. Mulai kembali dari daftar.',
            413: 'File terlalu besar. Pilih file sesuai batas ukuran.',
            419: 'Sesi kedaluwarsa. Muat ulang halaman dan coba lagi.',
            429: 'Terlalu banyak percobaan. Tunggu sebentar lalu coba lagi.',
        };
        throw new Error(Object.values(result.errors ?? {}).flat().join(' ') || messages[response.status]
            || 'Permintaan gagal. Coba lagi.');
    }

    async function showReview(result) {
        if (uploadModal?.open) uploadModal.close();
        if (manualModal?.open) manualModal.close();
        if (result.step === 'committed') {
            if (reviewModal.open) reviewModal.close();
            let message = result.message;
            try {
                const refreshed = await request(location.href);
                listing.innerHTML = refreshed.html;
                if (refreshed.page_url) history.replaceState(history.state, '', refreshed.page_url);
            } catch {
                message += ' Daftar belum dapat diperbarui. Muat ulang halaman untuk melihat data terbaru.';
            }
            notice.textContent = message;
            notice.hidden = false;
            notice.focus();

            return;
        }

        content.innerHTML = result.html;
        const actionTitle = content.querySelector('[data-cv-review-title]')?.dataset.cvReviewTitle;
        title.textContent = actionTitle ? 'Konfirmasi ' + actionTitle
            : (result.step === 'layout' ? 'Pilih Struktur Workbook' : 'Tinjau Data Import');
        if (!reviewModal.open) reviewModal.showModal();
        title.focus();
    }

    upload?.addEventListener('change', showFile);
    uploadModal?.querySelector('[data-cv-replace-file]').addEventListener('click', () => upload.click());
    showFile();
    page.addEventListener('click', event => {
        if (event.target.closest('[data-cv-open-import]')) {
            if (!pending && !reviewModal.open && !uploadModal.open) uploadModal.showModal();
        } else if (event.target.closest('[data-cv-close-review]') && !pending) {
            reviewModal.close();
        } else if (event.target.closest('[data-cv-retry-upload]') && !pending) {
            reviewModal.close();
            uploadForm.reset();
            showFile();
            showError(uploadForm.querySelector('[data-cv-fetch-error]'), '');
            uploadModal.showModal();
            upload.focus();
        }
    });
    content.addEventListener('change', event => {
        if (event.target.name === 'acknowledge') {
            event.target.form.querySelector('[type="submit"]').disabled = !event.target.checked;
        }
    });
    reviewModal.addEventListener('close', () => {
        if (!reviewModal.open) content.replaceChildren();
    });
    for (const modal of [uploadModal, manualModal, reviewModal].filter(Boolean)) {
        modal.addEventListener('cancel', event => {
            if (pending) event.preventDefault();
        });
        modal.addEventListener('click', event => {
            if (pending && event.target === modal) event.stopImmediatePropagation();
        }, true);
    }

    page.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches('[data-cv-fetch]')) return;
        event.preventDefault();
        const submit = form.querySelector('[type="submit"]');
        if (pending || !submit || submit.disabled) return;

        const modal = form.closest('dialog');
        const error = form.querySelector('[data-cv-fetch-error]');
        const body = new FormData(form);
        const label = submit.textContent;
        const controls = Array.from(modal.querySelectorAll(':is(button, input, select):not(:disabled)'));
        pending = true;
        notice.hidden = true;
        notice.textContent = '';
        form.setAttribute('aria-busy', 'true');
        controls.forEach(control => { control.disabled = true; });
        const busyLabel = { commit: 'Menyimpan…', manual: 'Menyiapkan konfirmasi…' };
        submit.textContent = busyLabel[form.dataset.cvFetch] ?? 'Membaca file…';
        showError(error, '');

        try {
            const result = await request(form.action, body);
            if (form === uploadForm) {
                uploadForm.reset();
                showFile();
            }
            await showReview(result);
        } catch (failure) {
            showError(error, failure.message);
            error.scrollIntoView({ block: 'nearest' });
        } finally {
            pending = false;
            form.removeAttribute('aria-busy');
            submit.textContent = label;
            controls.forEach(control => { control.disabled = false; });
            const acknowledge = form.elements.acknowledge;
            if (acknowledge) submit.disabled = !acknowledge.checked;
        }
    });

}

