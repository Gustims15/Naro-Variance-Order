export function initProfileDropdown() {
    const dropdown = document.getElementById('profileDropdown');
    const toggle = document.getElementById('profileToggle');
    const menu = document.getElementById('profileMenu');

    if (!dropdown || !toggle || !menu) {
        return;
    }

    function setOpen(isOpen) {
        menu.hidden = !isOpen;
        toggle.setAttribute('aria-expanded', String(isOpen));
        dropdown.classList.toggle('is-open', isOpen);
    }

    toggle.addEventListener('click', () => {
        setOpen(menu.hidden);
    });

    document.addEventListener('click', (event) => {
        if (!dropdown.contains(event.target)) {
            setOpen(false);
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !menu.hidden) {
            setOpen(false);
            toggle.focus();
        }
    });

    setOpen(false);
}