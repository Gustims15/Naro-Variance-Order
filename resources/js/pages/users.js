export function initUsersPage() {
    const modal = document.querySelector('dialog[data-reopen-user-modal]');
    if (modal && !modal.open) {
        modal.showModal();
    }

    const forms = document.querySelectorAll('form[data-user-submit]');
    forms.forEach(form => {
        form.addEventListener('submit', () => {
            form.setAttribute('aria-busy', 'true');
            form.querySelectorAll('button[type="submit"]').forEach(button => {
                button.disabled = true;
            });
        });
    });

    if (forms.length > 0) {
        window.addEventListener('pageshow', () => {
            forms.forEach(form => {
                form.removeAttribute('aria-busy');
                form.querySelectorAll('button[type="submit"]').forEach(button => {
                    button.disabled = false;
                });
            });
        });
    }
}
