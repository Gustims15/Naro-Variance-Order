export function initSidebar() {
    const wrapper = document.getElementById('appWrapper');
    const toggle = document.getElementById('sidebarToggle');
    const overlay = document.getElementById('sidebarOverlay');
    const sidebar = document.getElementById('sidebar');

    if (!wrapper || !toggle || !overlay || !sidebar) return;

    const mobile = matchMedia('(max-width: 768px)');

    function sync() {
        const expanded = mobile.matches
            ? wrapper.classList.contains('sidebar-open')
            : !wrapper.classList.contains('sidebar-collapsed');

        toggle.setAttribute('aria-expanded', String(expanded));
        sidebar.inert = !expanded;
    }

    toggle.addEventListener('click', () => {
        wrapper.classList.toggle(
            mobile.matches
                ? 'sidebar-open'
                : 'sidebar-collapsed'
        );

        sync();
    });

    overlay.addEventListener('click', () => {
        wrapper.classList.remove('sidebar-open');
        sync();
    });

    mobile.addEventListener('change', () => {
        wrapper.classList.remove(
            'sidebar-open',
            'sidebar-collapsed'
        );

        sync();
    });

    sync();
}