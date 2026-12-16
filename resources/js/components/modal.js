async function loadModalContent(modal, url) {
    const content = modal.querySelector('[data-modal-content]');
    const request = new AbortController();
    const cancel = () => request.abort();
    modal.addEventListener('close', cancel, { once: true });
    content.textContent = 'Memuat detail…';

    try {
        const response = await fetch(url, {
            signal: request.signal,
            redirect: 'error'
        });

        if (!response.ok) {
            throw new Error('Detail unavailable');
        }

        const html = await response.text();

        if (!request.signal.aborted) {
            content.innerHTML = html;
        }
    } catch {
        if (!request.signal.aborted) {
            content.textContent = 'Detail aktivitas tidak dapat dimuat.';
        }
    } finally {
        modal.removeEventListener('close', cancel);
    }
}

export function initModals() {

    document.querySelectorAll('[data-open-modal]').forEach(button => {
        button.addEventListener('click', async () => {
            const modal = document.getElementById(
                button.dataset.openModal
            );

            if (modal && !modal.open) {
                const popover = button.closest('.action-popover:popover-open');
                const trigger = popover?.previousElementSibling;

                if (popover) {
                    popover.hidePopover();

                    modal.addEventListener(
                        'close',
                        () => trigger?.focus(),
                        { once: true }
                    );
                }

                modal.showModal();

                if (button.dataset.modalUrl) {
                    await loadModalContent(modal, button.dataset.modalUrl);
                }
            }
        });
    });

    document.querySelectorAll('dialog.modal').forEach(modal => {

        modal.querySelectorAll('[data-close-modal]').forEach(button => {
            button.addEventListener('click', () => {
                if (!modal.hasAttribute('data-modal-locked')) {
                    modal.close();
                }
            });
        });

        modal.addEventListener('cancel', event => {
            if (modal.hasAttribute('data-modal-locked')) {
                event.preventDefault();
            }
        });

        modal.addEventListener('click', event => {
            if (
                modal.hasAttribute('data-modal-locked') ||
                event.target !== modal
            ) {
                return;
            }

            const rect = modal.getBoundingClientRect();

            const outside =
                event.clientX < rect.left ||
                event.clientX > rect.right ||
                event.clientY < rect.top ||
                event.clientY > rect.bottom;

            if (outside) {
                modal.close();
            }
        });
    });
}