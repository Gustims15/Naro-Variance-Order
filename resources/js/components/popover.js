export function initPopovers() {
    document.addEventListener('toggle', event => {
        const popover = event.target;
        if (event.newState !== 'open' || !popover.matches('.action-popover')) return;

        const trigger = popover.previousElementSibling;
        if (!trigger) return;

        const anchor = trigger.getBoundingClientRect();
        const { width, height } = popover.getBoundingClientRect();
        const maxLeft = Math.max(8, window.innerWidth - width - 8);
        const maxTop = Math.max(8, window.innerHeight - height - 8);
        const preferredTop = anchor.bottom + height + 8 <= window.innerHeight
            ? anchor.bottom + 4
            : Math.max(8, anchor.top - height - 4);
        popover.style.left = Math.min(maxLeft, Math.max(8, anchor.right - width)) + 'px';
        popover.style.top = Math.min(maxTop, preferredTop) + 'px';
    }, true);

    function dismissPopover(event) {
        const open = document.querySelector('.action-popover:popover-open');
        if (open && (!(event.target instanceof Node) || !open.contains(event.target))) {
            open.hidePopover();
        }
    }

    window.addEventListener('resize', dismissPopover);
    window.addEventListener('scroll', dismissPopover, { capture: true, passive: true });
}
