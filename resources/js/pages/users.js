export function initUsersPage() {

    const form = document.getElementById('userForm');

    if (form) {
        form.addEventListener('submit', event => {
            event.preventDefault();
        });
    }
}