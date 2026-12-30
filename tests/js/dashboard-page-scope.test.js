import test from 'node:test';
import assert from 'node:assert/strict';
import { register } from 'node:module';

register('data:text/javascript,' + encodeURIComponent(
    "export async function resolve(s,c,n){return n(s.startsWith('.')&&!/\\.[a-z]+$/i.test(s)?s+'.js':s,c)}"
));
const { initDashboardPage } = await import('../../resources/js/pages/dashboard.js');

class Element {
    constructor() {
        this.value = '';
        this.textContent = '';
        this.dataset = {};
        this.options = [];
        this.listeners = {};
        this.classList = { remove() {}, toggle() {} };
    }
    addEventListener(type, handler) { (this.listeners[type] ??= []).push(handler); }
    fire(type) { for (const handler of this.listeners[type] ?? []) handler({preventDefault() {}}); }
    replaceChildren(...options) {
        this.options = options;
        this.value = options[0]?.value ?? '';
    }
    appendChild(fragment) { this.options.push(...fragment.children); }
    get selectedOptions() { return this.options.filter(option => option.value === this.value); }
    setAttribute() {}
    removeAttribute() {}
    closest() {
        this.context ??= new Element();
        return {querySelector: () => this.context};
    }
}

const settle = () => new Promise(resolve => setImmediate(resolve));

test('dashboard starts empty, requests a single valid scope and never fetches on reset', async () => {
    const nodes = new Map();
    const get = name => {
        if (!nodes.has(name)) nodes.set(name, new Element());
        return nodes.get(name);
    };
    const weekly = new Element(), monthly = new Element();
    weekly.value = 'weekly'; monthly.value = 'monthly'; weekly.checked = true;
    const form = get('dashboardFilterForm');
    form.querySelector = selector => selector.includes(':checked')
        ? monthly.checked ? monthly : weekly
        : selector.includes('monthly') ? monthly : weekly;
    form.querySelectorAll = () => [weekly, monthly];
    get('dashboardPage').dataset.dashboardUrl = '/dashboard';
    get('dashboardPage').querySelector = () => null;
    get('dashboardPage').closest = () => null;
    get('filterModal').close = () => get('filterModal').fire('close');
    const maker = get('dashboardCarMaker'), lane = get('dashboardModelType'), apply = get('applyDashboardFilter');
    maker.options = [{value:'', textContent:'Pilih CarMaker'}, {value:'5', textContent:'Maker A'}, {value:'6', textContent:'Maker B'}];
    lane.dataset.sourceUrl = '/car-models';
    apply.disabled = true;
    globalThis.document = {
        getElementById: get,
        createDocumentFragment: () => ({children: [], appendChild(option) { this.children.push(option); }})
    };
    globalThis.location = {href:'http://localhost/dashboard'};
    globalThis.window = {location:{origin:'http://localhost'}};
    globalThis.Option = class {
        constructor(text, value) { this.textContent = text; this.value = value; this.dataset = {}; }
    };
    const requested = [];
    globalThis.fetch = async input => {
        const url = new URL(input);
        requested.push(url);
        const model = url.searchParams.get('customer_id') === '5' ? 12 : 22;
        const payload = url.pathname === '/car-models'
            ? {data:[{id:model, customer_id:Number(url.searchParams.get('customer_id')), name:'Lane ' + model}]}
            : url.searchParams.get('dashboard_data') === 'periods'
                ? {periods:['2026-12-21','2026-12-14'], months:['2026-12']}
                : {
                    mode:url.searchParams.get('mode'), start:url.searchParams.get('start'), end:url.searchParams.get('end'),
                    snapshot_count:1, ready_count:1, total_products:1, total_qty:'10',
                    period_comparison:{previous_qty:'10', current_qty:'10', net_variance:'0', variance_rate:'0'},
                    order_trend:[], actual_forecast:[], week_over_week:[], order_family:null
                };
        return {ok:true, json:async () => payload};
    };

    initDashboardPage();
    assert.equal(requested.length, 0);
    get('openFilterModal').fire('click');
    await settle();
    assert.equal(requested.length, 0);
    assert.equal(apply.disabled, true);
    maker.value = '5'; maker.fire('change');
    await settle();
    assert.equal(requested.length, 1);
    assert.equal(lane.value, '');
    assert.equal(apply.disabled, true);
    assert.deepEqual(lane.options.map(option => option.value), ['', '12']);
    lane.value = '12'; lane.fire('change');
    await settle();
    assert.equal(requested.length, 2);
    assert.equal(apply.disabled, false);
    assert.equal(requested[1].searchParams.get('model_id'), '12');
    form.fire('submit');
    await settle();
    assert.equal(requested.length, 3);
    assert.equal(requested[2].searchParams.get('customer_id'), '5');
    assert.equal(requested[2].searchParams.get('model_id'), '12');
    assert.equal(requested[2].searchParams.get('compact'), '1');
    assert.equal(get('dashboardScopeCarMaker').textContent, 'Maker A');
    assert.equal(get('dashboardScopeCarLane').textContent, 'Lane 12');
    get('openFilterModal').fire('click');
    await settle();
    assert.equal(lane.value, '12');
    assert.equal(apply.disabled, false);
    const beforeReset = requested.length;
    get('resetDashboardFilter').fire('click');
    await settle();
    assert.equal(requested.length, beforeReset);
    assert.equal(apply.disabled, true);
    assert.equal(maker.value, '');
    assert.equal(lane.value, '');
    assert.equal(get('dashboardStartDate').value, '');
    form.fire('submit');
    await settle();
    assert.equal(requested.length, beforeReset);
    maker.value = '6'; maker.fire('change');
    await settle();
    assert.deepEqual(lane.options.map(option => option.value), ['', '22']);
    assert.equal(apply.disabled, true);
    lane.value = '22'; lane.fire('change');
    await settle();
    weekly.checked = false; monthly.checked = true; monthly.fire('change');
    assert.equal(apply.disabled, false);
    form.fire('submit');
    await settle();
    const last = requested.at(-1);
    assert.equal(last.searchParams.get('mode'), 'monthly');
    assert.equal(last.searchParams.get('customer_id'), '6');
    assert.equal(last.searchParams.get('model_id'), '22');
    assert.equal(last.searchParams.get('month'), '2026-12');
    assert.ok(requested.every(url => url.searchParams.get('customer_id')));
    assert.ok(requested.filter(url => url.pathname === '/dashboard').every(url => url.searchParams.get('model_id')));
});
