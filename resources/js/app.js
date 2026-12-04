import { initSidebar } from './components/sidebar';
import { initModals } from './components/modal';
import { initDashboardPage } from './pages/dashboard';
import { initImportPage } from './pages/import';
import { initUsersPage } from './pages/users';

document.addEventListener('DOMContentLoaded', () => {

    initSidebar();
    initDashboardPage();
    initModals();
    initImportPage();
    initUsersPage();

    const password = document.getElementById('password');
    const toggle = document.getElementById('passwordToggle');

    if (password && toggle) {

        toggle.addEventListener('click', () => {
            const show = password.type === 'password';
            password.type = show ? 'text' : 'password';

            toggle.setAttribute(
                'aria-pressed',
                String(show)
            );
        });
    }

    const form = document.getElementById('loginForm');

    if (form) {
        form.addEventListener('submit', event => {
            event.preventDefault();

            const message =
                document.getElementById('loginMessage');

            message.textContent =
                'Login belum terhubung ke database.';

            message.hidden = false;

        });
    }
});
