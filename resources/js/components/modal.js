export function initModals() {

    document.querySelectorAll('[data-open-modal]').forEach(button => {
        button.addEventListener('click', () => {
            const modal = document.getElementById(
                button.dataset.openModal
            );

            if (modal && !modal.open) {
                modal.showModal();
            }
        });
    });

    document.querySelectorAll('dialog.modal').forEach(modal => {

        modal.querySelectorAll('[data-close-modal]').forEach(button => {
            button.addEventListener('click', () => modal.close());
        });

        modal.addEventListener('click', event => {
            if (event.target !== modal) return;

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
