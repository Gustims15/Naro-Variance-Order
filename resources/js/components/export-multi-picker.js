/** Selection is bounded to available options and never contains duplicate IDs. */
export function createPickerSelection() {
    let available = new Set(), selected = new Set();
    return {
        ids: () => [...selected],
        has: id => selected.has(id),
        setOptions(ids, preferred = [...selected]) {
            available = new Set(ids);
            selected = new Set(preferred.filter(id => available.has(id)));
        },
        toggle(id, checked) { if (available.has(id) && checked) selected.add(id); else selected.delete(id); },
        all() { selected = new Set(available); },
        clear() { selected.clear(); },
    };
}
/** Empty ID selection retains the export API's existing "all carmakers" contract. */
export function createExportMultiPicker(root, onChange, { entity = 'CarMaker', emptyMeansAll = true, valueType = 'number', onOpen = null } = {}) {
    const trigger = root.querySelector('button');
    const caption = root.querySelector('[data-picker-caption]');
    const panel = root.querySelector('.export-picker-panel');
    const search = root.querySelector('[data-picker-search]');
    const all = root.querySelector('[data-picker-all]');
    const list = root.querySelector('[data-picker-list]');
    const status = root.querySelector('[data-picker-status]');
    const selected = createPickerSelection();
    const clear = root.querySelector('[data-picker-clear]');
    let options = [];
    const normalizeValue = value => valueType === 'string' ? String(value) : Number(value);

    function labels() {
        return selected.ids().length ? options.filter(item => selected.has(item.id)).map(item => item.label) : [emptyMeansAll ? `Semua ${entity}` : `Pilih ${entity}`];
    }
    function refresh() {
        all.checked = emptyMeansAll ? selected.ids().length === 0 : options.length > 0 && selected.ids().length === options.length;
        all.indeterminate = selected.ids().length > 0 && selected.ids().length < options.length;
        clear.disabled = selected.ids().length === 0;
        caption.textContent = selected.ids().length ? `${selected.ids().length} ${entity} dipilih` : (emptyMeansAll ? `Semua ${entity}` : `0 ${entity} dipilih`);
        trigger.title = labels().join(', ');
        list.querySelectorAll('input').forEach(input => { input.checked = selected.has(normalizeValue(input.value)); });
    }
    function filter() {
        const query = search.value.trim().toLocaleLowerCase('id-ID');
        let visible = 0;
        list.querySelectorAll('label').forEach(label => {
            label.hidden = !label.textContent.toLocaleLowerCase('id-ID').includes(query);
            if (!label.hidden) visible++;
        });
        status.textContent = visible ? `${visible} ${entity} tersedia` : `${entity} tidak ditemukan.`;
    }
    function close(restoreFocus = false) {
        panel.hidden = true;
        trigger.setAttribute('aria-expanded', 'false');
        if (restoreFocus && !trigger.matches(':disabled')) trigger.focus();
    }
    function open() {
        if (trigger.matches(':disabled')) return;
        panel.hidden = false;
        trigger.setAttribute('aria-expanded', 'true');
        search.value = '';
        filter();
        search.focus({ preventScroll: true });
        onOpen?.();
    }
    trigger.addEventListener('click', () => { if (panel.hidden) open(); else close(); });
    trigger.addEventListener('keydown', event => {
        if (event.key === 'ArrowDown') { event.preventDefault(); open(); }
    });
    search.addEventListener('input', filter);
    all.addEventListener('change', () => {
        if (emptyMeansAll || !all.checked) selected.clear(); else selected.all();
        refresh(); onChange();
    });
    clear.addEventListener('click', () => { selected.clear(); refresh(); onChange(); });
    root.addEventListener('keydown', event => {
        if (panel.hidden) return;
        if (event.key === 'Escape') {
            event.preventDefault(); event.stopPropagation(); close(true);
        } else if (event.key === 'Enter' && event.target.matches('input')) {
            // Searching/selecting carmakers must never submit the export form.
            event.preventDefault();
            if (event.target.type === 'checkbox') event.target.click();
        } else if (['ArrowDown', 'ArrowUp'].includes(event.key)) {
            const targets = [search, all, ...Array.from(list.querySelectorAll('label:not([hidden]) input'))];
            const index = targets.indexOf(document.activeElement);
            if (index >= 0) {
                event.preventDefault();
                targets[Math.max(0, Math.min(targets.length - 1, index + (event.key === 'ArrowDown' ? 1 : -1)))].focus();
            }
        }
    });
    root.addEventListener('focusout', event => { if (!root.contains(event.relatedTarget)) close(); });
    document.addEventListener('pointerdown', event => { if (!root.contains(event.target)) close(); });

    return {
        ids: selected.ids, close, open,
        setStatus(message) { status.textContent = message; },
        setDisabled(disabled) { trigger.disabled = disabled; if (disabled) close(); },
        setOptions(items, preferred) {
            options = [...new Map(items.map(item => {
                const id = normalizeValue(item.id);
                return [id, { id, label: item.label }];
            })).values()];
            selected.setOptions(options.map(item => item.id), preferred === undefined ? selected.ids() : [normalizeValue(preferred)]);
            list.replaceChildren(...options.map(item => {
                const label = document.createElement('label');
                label.className = 'export-picker-option';
                const input = document.createElement('input');
                input.type = 'checkbox'; input.value = String(item.id);
                const text = document.createElement('span'); text.textContent = item.label;
                input.addEventListener('change', () => {
                    selected.toggle(item.id, input.checked);
                    refresh(); onChange();
                });
                label.append(input, text);
                return label;
            }));
            refresh(); filter();
        },
    };
}
