export function initUsersPage() {
    document.querySelectorAll('.user-edit-modal').forEach(modal => {
        modal.addEventListener('close', () => modal.querySelector('form').reset());
    });

    const resetModal = document.getElementById('resetUserPasswordModal');
    if (resetModal) {
        const resetForm = resetModal.querySelector('form');
        const accountName = resetModal.querySelector('[data-reset-name]');
        const accountUsername = resetModal.querySelector('[data-reset-username]');
        const errors = resetModal.querySelector('[data-reset-errors]');
        const toggles = resetModal.querySelectorAll('[data-password-toggle]');

        document.querySelectorAll('[data-reset-url]').forEach(trigger => {
            trigger.addEventListener('click', () => {
                trigger.closest('dialog[open]')?.close();
                resetForm.action = trigger.dataset.resetUrl;
                accountName.textContent = trigger.dataset.resetName;
                accountUsername.textContent = trigger.dataset.resetUsername;
                if (errors) errors.hidden = true;
            }, { capture: true });
        });

        resetModal.addEventListener('close', () => {
            resetForm.reset();
            toggles.forEach(toggle => {
                document.getElementById(toggle.getAttribute('aria-controls')).type = 'password';
                toggle.setAttribute('aria-pressed', 'false');
            });
        });
    }

    const modal = document.querySelector('dialog[data-reopen-user-modal]');
    if (modal && !modal.open) {
        modal.showModal();
    }

    const forms = document.querySelectorAll('form[data-user-submit]');
    forms.forEach(form => {
        const passwords = form.querySelectorAll('[data-new-password]');
        const encoder = new TextEncoder();
        const validatePasswords = () => {
            passwords.forEach(field => {
                field.setCustomValidity('');
                if (field.validity.valueMissing) {
                    field.setCustomValidity(field.dataset.requiredMessage);
                } else if (field.validity.patternMismatch || field.value.includes('\0')
                    || encoder.encode(field.value).length > Number(field.dataset.maxBytes)) {
                    field.setCustomValidity(field.dataset.passwordMessage);
                } else if (field.name === 'password_confirmation' && field.value !== form.elements.password.value) {
                    field.setCustomValidity(field.dataset.confirmationMessage);
                }
            });
        };
        passwords.forEach(field => {
            field.addEventListener('input', validatePasswords);
            field.addEventListener('change', validatePasswords);
            field.addEventListener('invalid', validatePasswords);
        });
        form.addEventListener('reset', () => passwords.forEach(field => field.setCustomValidity('')));
        form.addEventListener('submit', event => {
            validatePasswords();
            if (!form.reportValidity()) {
                event.preventDefault();
                return;
            }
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
