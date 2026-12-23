const quantity = new Intl.NumberFormat('id-ID', {maximumFractionDigits: 3});
const percent = new Intl.NumberFormat('id-ID', {style: 'percent', maximumFractionDigits: 2});
const colors = ['#345bdd', '#97c4ff', '#687ac7', '#263b82', '#58a5cf', '#9687ce', '#4f78a4', '#b1bce2'];
const ns = 'http://www.w3.org/2000/svg';

function node(tag, attrs = {}, value = null) {
    const el = document.createElementNS(ns, tag);
    for (const [key, val] of Object.entries(attrs)) el.setAttribute(key, String(val));
    if (value !== null) el.textContent = value;
    return el;
}

export function familySegments(items, total) {
    let offset = 0;
    return items.map((item, i) => {
        const share = Number(item.qty) / total;
        const angle = (offset + share / 2) * Math.PI * 2 - Math.PI / 2;
        const segment = {...item, share, offset, angle, color: colors[i % colors.length]};
        offset += share;
        return segment;
    });
}

// Filled annular slices give each family its own precise pointer hit area.
export function familySlicePath(offset, share) {
    const cx = 120, cy = 120, outer = 108, inner = 67;
    const point = (r, turns) => {
        const angle = (turns - 0.25) * 2 * Math.PI;
        return [cx + r * Math.cos(angle), cy + r * Math.sin(angle)].join(' ');
    };
    if (share >= 1 - 1e-12) {
        return `M ${point(outer, 0)} A ${outer} ${outer} 0 1 1 ${point(outer, .5)} A ${outer} ${outer} 0 1 1 ${point(outer, 0)} Z M ${point(inner, 0)} A ${inner} ${inner} 0 1 0 ${point(inner, .5)} A ${inner} ${inner} 0 1 0 ${point(inner, 0)} Z`;
    }
    const end = offset + share, large = share > .5 ? 1 : 0;
    return `M ${point(outer, offset)} A ${outer} ${outer} 0 ${large} 1 ${point(outer, end)} L ${point(inner, end)} A ${inner} ${inner} 0 ${large} 0 ${point(inner, offset)} Z`;
}

function html(tag, className, value) {
    const el = document.createElement(tag);
    if (className) el.className = className;
    if (value !== undefined) el.textContent = value;
    return el;
}

export function renderOrderFamily(container, context, data) {
    const dates = (data?.sr_dates ?? []).map(date => {
        const [, month, day] = date.split('-');
        return Number(month) + '/' + Number(day);
    });
    context.textContent = 'Qty SR terakhir' + (dates.length ? ' · ' + dates.join(', ') : '');
    container.replaceChildren();
    if (data?.total_qty == null) {
        container.textContent = 'Qty Family belum tersedia.';
        return;
    }
    const total = Number(data.total_qty);
    if (total === 0) {
        container.textContent = 'Total Qty SR terakhir: 0';
        return;
    }

    const segments = familySegments(data.items, total);
    const layout = html('div', 'dashboard-family-layout');
    const stage = html('div', 'dashboard-family-stage');
    // The visible legend buttons provide an equivalent keyboard-accessible interaction.
    const svg = node('svg', {viewBox: '0 0 240 240', 'aria-hidden': 'true', class: 'dashboard-family-svg'});
    const center = html('div', 'dashboard-family-center');
    center.setAttribute('aria-hidden', 'true');
    const centerName = html('span', 'family-center-name');
    const centerQty = html('strong', '', quantity.format(total));
    const centerCaption = html('span', '', 'Total Qty');
    centerName.hidden = true;
    center.append(centerName, centerQty, centerCaption);
    stage.append(svg, center);

    const list = html('ul', 'dashboard-family-list');
    list.setAttribute('aria-label', 'Rincian Qty Family');
    const arcs = [], buttons = [];
    let hovered = null, focused = null, selected = null;

    function update() {
        const active = hovered ?? focused ?? selected;
        const item = active === null ? null : segments[active];
        centerName.hidden = item === null;
        centerName.textContent = item?.family ?? '';
        centerQty.textContent = quantity.format(item?.qty ?? total);
        centerCaption.textContent = item ? percent.format(item.share) + ' dari total' : 'Total Qty';
        arcs.forEach((arc, index) => {
            arc.classList.toggle('is-active', active === index);
            arc.classList.toggle('is-muted', active !== null && active !== index);
            buttons[index].classList.toggle('is-active', active === index);
            buttons[index].setAttribute('aria-pressed', String(selected === index));
        });
    }
    function reset() {
        hovered = focused = selected = null;
        update();
    }
    function toggle(index) {
        if (selected === index) {
            // Also clear hover/focus so a second click immediately shows the total.
            reset();
        } else {
            selected = index;
            update();
        }
    }
    function bindHover(element, index) {
        element.addEventListener('pointerenter', event => {
            if (event.pointerType === 'touch') return;
            hovered = index;
            // A mouse preview must not restore a previous pinned selection.
            selected = null;
            focused = null;
            update();
        });
        element.addEventListener('pointerleave', event => {
            // Touch has no persistent hover; allow a tap to remain visible.
            if (event.pointerType === 'touch') return;
            if (hovered === index) hovered = null;
            if (selected === index) selected = null;
            if (focused === index) focused = null;
            update();
        });
        element.addEventListener('pointercancel', reset);
    }

    for (const [index, item] of segments.entries()) {
        const arc = node('path', {d: familySlicePath(item.offset, item.share),
            fill: item.color, 'fill-rule': 'evenodd', class: 'dashboard-family-segment'});
        const li = html('li');
        const button = html('button');
        button.type = 'button';
        button.setAttribute('aria-pressed', 'false');
        const dot = html('i');
        dot.style.backgroundColor = item.color;
        dot.setAttribute('aria-hidden', 'true');
        const name = html('span', 'family-legend-name', item.family);
        const values = html('span', 'family-legend-values');
        values.append(html('strong', '', quantity.format(item.qty)), html('small', '', percent.format(item.share)));
        button.append(dot, name, values);
        li.append(button);
        list.append(li);
        svg.append(arc);
        arcs.push(arc);
        buttons.push(button);
        bindHover(arc, index);
        bindHover(button, index);
        arc.addEventListener('click', event => {
            event.stopPropagation();
            toggle(index);
        });
        button.addEventListener('click', event => {
            event.stopPropagation();
            toggle(index);
        });
        button.addEventListener('focus', () => {
            if (button.matches(':focus-visible')) { focused = index; update(); }
        });
        button.addEventListener('blur', () => {
            if (focused === index) focused = null;
            if (selected === index) selected = null;
            update();
        });
    }
    // Clicking the donut hole or a blank part of the card returns to Total Qty.
    layout.addEventListener('click', reset);
    layout.addEventListener('pointerleave', event => {
        if (event.pointerType !== 'touch') reset();
    });
    layout.addEventListener('keydown', event => {
        if (event.key === 'Escape') reset();
    });
    layout.append(stage, list);
    container.append(layout);
    update();
}
