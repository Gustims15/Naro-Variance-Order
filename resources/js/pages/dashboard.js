import { initDashboardExport } from './dashboard-export';
import { createCarModelLoader } from '../components/car-model-loader';

export function initDashboardPage() {

    const page = document.getElementById('dashboardPage');

    if (!page) return;

    const get = id => document.getElementById(id);

    const customer = get('dashboardCustomer');
    const modelType = get('dashboardModelType');
    const period = get('dashboardPeriod');
    const modal = get('filterModal');
    const form = get('dashboardFilterForm');
    const modelStatus = get('dashboardModelTypeStatus');
    const applyButton = get('applyDashboardFilter');

    let active = {
        customer: 'all',
        modelType: 'all',
        period: ''
    };

    let activeModelOptions = modelType.cloneNode(true);

    let activeModelStatus = {
        state: 'idle',
        message: modelStatus.textContent.trim()
    };

    const modelLoader = createCarModelLoader({
        select: modelType,
        status: modelStatus,

        onStateChange(state) {

            applyButton.disabled = [
                'idle',
                'loading',
                'error'
            ].includes(state);

        }
    });

    initDashboardExport(page, () => ({
        customer: {
            select: customer,
            value: active.customer
        },
        modelType: {
            select: activeModelOptions,
            value: active.modelType
        },
        period: {
            select: period,
            value: active.period
        }
    }));

    customer.addEventListener('change', () => {

        modelLoader.load(
            customer.value,
            'all'
        );

    });

    get('openFilterModal').addEventListener('click', () => {

        customer.value = active.customer;
        period.value = active.period;

        modelLoader.load(
            active.customer,
            active.modelType
        );

    });

    get('resetDashboardFilter').addEventListener('click', () => {

        customer.value = 'all';
        period.value = '';

        modelLoader.load(
            'all',
            'all'
        );

    });

    form.addEventListener('submit', event => {

        event.preventDefault();

        if (![
            'ready',
            'empty',
            'warning'
        ].includes(modelLoader.getState())) {
            return;
        }

        active = {
            customer: customer.value,
            modelType: modelType.value || 'all',
            period: period.value
        };

        activeModelOptions = modelType.cloneNode(true);
        activeModelOptions.value = active.modelType;

        activeModelStatus = {
            state: modelLoader.getState(),
            message: modelStatus.textContent.trim()
        };

        const scope = [
            customer,
            modelType
        ].map(select =>
            select.selectedOptions[0]?.textContent.trim() ?? '—'
        ).join(' · ');

        const periodLabel = period.value
            ? period.selectedOptions[0]?.textContent.trim() ?? '—'
            : '—';

        get('dashboardScope').textContent =
            `${scope} · ${periodLabel}`;

        page.querySelectorAll(
            '[data-chart-scope]'
        ).forEach(element => {
            element.textContent = scope;
        });

        modal.close();

    });

    modal.addEventListener('close', () => {

        if (modal.open) return;

        modelLoader.cancel();

        customer.value = active.customer;
        period.value = active.period;

        modelType.replaceChildren(
            ...Array.from(
                activeModelOptions.options,
                option => option.cloneNode(true)
            )
        );

        modelType.value = active.modelType;
        modelType.disabled = activeModelOptions.disabled;

        modelType.setAttribute(
            'aria-busy',
            'false'
        );

        modelStatus.textContent =
            activeModelStatus.message;

        modelStatus.dataset.state =
            activeModelStatus.state;

        applyButton.disabled = true;

    });
}
