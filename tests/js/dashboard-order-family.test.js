import test from 'node:test';
import assert from 'node:assert/strict';
import { familySegments, familySlicePath, renderOrderFamily } from '../../resources/js/components/dashboard-order-family.js';

test('one family occupies the entire donut', () => {
    const [item] = familySegments([{family:'BODY', qty:'100'}], 100);
    assert.equal(item.share, 1);
    assert.equal(item.offset, 0);
});
test('multiple families use actual quantity shares', () => {
    const items = familySegments([{family:'BODY', qty:'30'}, {family:'DOOR', qty:'70'}], 100);
    assert.equal(items[0].share, 0.3);
    assert.equal(items[1].offset, 0.3);
    assert.equal(items[1].share, 0.7);
});


test('single family uses a closed full ring, without an invalid SVG arc', () => {
    const path = familySlicePath(0, 1);
    assert.equal((path.match(/ A /g) ?? []).length, 4);
    assert.ok(!path.includes('NaN'));
    assert.ok(path.endsWith('Z'));
});

test('multiple family slices have finite independent paths', () => {
    const first = familySlicePath(0, .7);
    const second = familySlicePath(.7, .3);
    assert.notEqual(first, second);
    assert.ok(!first.includes('NaN') && !second.includes('NaN'));
});

// A small DOM stand-in exercises state/handlers without browser-only dependencies.
class TestElement {
    constructor(tag) {
        this.tag = tag;
        this.children = [];
        this.attributes = {};
        this.handlers = {};
        this.style = {};
        this.classes = new Set();
        this.classList = {toggle: (name, enabled) => enabled ? this.classes.add(name) : this.classes.delete(name)};
        this.textContent = '';
    }
    append(...children) { this.children.push(...children); }
    replaceChildren(...children) { this.children = children; this.textContent = ''; }
    setAttribute(name, value) { this.attributes[name] = String(value); }
    addEventListener(name, handler) { (this.handlers[name] ??= []).push(handler); }
    matches() { return true; }
    dispatch(name, event = {}) { for (const fn of this.handlers[name] ?? []) fn({stopPropagation() {}, ...event}); }
}

test('hover, selection, keyboard reset, single family and empty data', () => {
    const oldDocument = globalThis.document;
    globalThis.document = {
        createElement: tag => new TestElement(tag),
        createElementNS: (_, tag) => new TestElement(tag)
    };
    try {
        const container = new TestElement('div'), context = new TestElement('span');
        const data = {sr_dates:['2026-12-14'], total_qty:'9470',
            items:[{family:'OTHER',qty:'4440'}, {family:'DOOR',qty:'2880'}, {family:'BODY',qty:'2150'}]};
        renderOrderFamily(container, context, data);
        const [layout] = container.children;
        const [stage, list] = layout.children;
        const [svg, center] = stage.children;
        const [name, qty, caption] = center.children;
        const [other, door, body] = svg.children;
        const buttons = list.children.map(li => li.children[0]);
        assert.equal(qty.textContent, '9.470');
        assert.equal(context.textContent, 'Qty SR terakhir · 12/14');
        door.dispatch('pointerenter', {pointerType:'mouse'});
        assert.equal(name.textContent, 'DOOR');
        assert.equal(qty.textContent, '2.880');
        assert.equal(caption.textContent, '30,41% dari total');
        assert.ok(other.classes.has('is-muted'));
        door.dispatch('pointerleave');
        assert.equal(qty.textContent, '9.470');
        // A clicked mouse segment must reset when the pointer leaves it.
        body.dispatch('pointerenter', {pointerType:'mouse'});
        body.dispatch('click');
        assert.equal(buttons[2].attributes['aria-pressed'], 'true');
        assert.equal(qty.textContent, '2.150');
        body.dispatch('pointerleave', {pointerType:'mouse'});
        assert.equal(qty.textContent, '9.470');
        assert.equal(buttons[2].attributes['aria-pressed'], 'false');
        assert.ok(!other.classes.has('is-muted'));
        assert.ok(!body.classes.has('is-active'));

        // Clicking again while still hovered clears the displayed detail immediately.
        buttons[2].dispatch('pointerenter', {pointerType:'mouse'});
        buttons[2].dispatch('click');
        buttons[2].dispatch('click');
        assert.equal(qty.textContent, '9.470');

        // Touch taps keep details until a second tap or a tap on the blank chart area.
        other.dispatch('pointerenter', {pointerType:'touch'});
        other.dispatch('pointerleave', {pointerType:'touch'});
        other.dispatch('click');
        assert.equal(qty.textContent, '4.440');
        other.dispatch('pointerleave', {pointerType:'touch'});
        layout.dispatch('pointerleave', {pointerType:'touch'});
        assert.equal(qty.textContent, '4.440');
        other.dispatch('click');
        assert.equal(qty.textContent, '9.470');
        door.dispatch('click');
        layout.dispatch('click');
        assert.equal(qty.textContent, '9.470');

        // Keyboard focus and activation still present details and can be reset.
        buttons[1].dispatch('focus');
        assert.equal(qty.textContent, '2.880');
        buttons[1].dispatch('click');
        buttons[1].dispatch('blur');
        assert.equal(qty.textContent, '9.470');
        buttons[0].dispatch('focus');
        layout.dispatch('keydown', {key:'Escape'});
        assert.equal(qty.textContent, '9.470');
        // Leaving the entire chart also clears all detail state.
        body.dispatch('click');
        layout.dispatch('pointerleave', {pointerType:'mouse'});
        assert.equal(qty.textContent, '9.470');
        renderOrderFamily(container, context, {...data, items:[{family:'BODY',qty:'9470'}]});
        const [singleStage, singleList] = container.children[0].children;
        assert.equal(singleStage.children[0].children.length, 1);
        assert.equal(singleList.children[0].children[0].children[2].children[1].textContent, '100%');
        renderOrderFamily(container, context, {...data, total_qty:null});
        assert.equal(container.textContent, 'Qty Family belum tersedia.');
    } finally {
        globalThis.document = oldDocument;
    }
});
