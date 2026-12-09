import { initSidebar } from './components/sidebar';
import { initModals } from './components/modal';
import { initPopovers } from './components/popover';
import { initProfileDropdown } from './components/profile';
import { initDashboardPage } from './pages/dashboard';
import { initImportPage } from './pages/import';
import { initUsersPage } from './pages/users';
import { initMasterCvPage } from './pages/master-cv';
import { initCustomersPage } from './pages/customers';

document.addEventListener('DOMContentLoaded', () => {

    initSidebar();
    initProfileDropdown();
    initDashboardPage();
    initModals();
    initPopovers();
    initImportPage();
    initUsersPage();
    initMasterCvPage();
    initCustomersPage();

    document.querySelectorAll('[data-password-toggle]').forEach(toggle => {
        const password = document.getElementById(toggle.getAttribute('aria-controls'));
        if (!password) return;

        toggle.addEventListener('click', () => {
            const show = password.type === 'password';
            password.type = show ? 'text' : 'password';

            toggle.setAttribute(
                'aria-pressed',
                String(show)
            );
        });
    });

    const form = document.getElementById('loginForm');

    if (form) {
        const submit = form.querySelector('button[type="submit"]');
        const label = submit.textContent;

        form.addEventListener('submit', () => {
            submit.disabled = true;
            submit.textContent = 'Sedang masuk…';
            form.setAttribute('aria-busy', 'true');
        });

        window.addEventListener('pageshow', () => {
            submit.disabled = false;
            submit.textContent = label;
            form.removeAttribute('aria-busy');
        });
    }
});
