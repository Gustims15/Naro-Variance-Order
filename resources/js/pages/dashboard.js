export function initDashboardPage() {

    const page = document.getElementById('dashboardPage');

    if (!page) return;

    const get = id => document.getElementById(id);

    const customer = get('dashboardCustomer');
    const modelType = get('dashboardModelType');
    const period = get('dashboardPeriod');
    const modal = get('filterModal');

    let active = {
        customer: 'all',
        modelType: 'all',
        period: ''
    };

    customer.addEventListener('change', () => {
        modelType.value = 'all';
    });

    get('openFilterModal').addEventListener('click', () => {
        customer.value = active.customer;
        modelType.value = active.modelType;
        period.value = active.period;
    });

    get('resetDashboardFilter').addEventListener('click', () => {
        customer.value = 'all';
        modelType.value = 'all';
        period.value = '';
    });

    get('dashboardFilterForm').addEventListener('submit', event => {

        event.preventDefault();
        active = {
            customer: customer.value,
            modelType: modelType.value,
            period: period.value
        };

        const scope = [customer, modelType].map(select => select.selectedOptions[0].textContent.trim()).join(' · ');
        const periodLabel = period.value ? period.selectedOptions[0].textContent.trim() : '—';
        get('dashboardScope').textContent =
            `${scope} · ${periodLabel}`;

        page.querySelectorAll('[data-chart-scope]').forEach(element => {
            element.textContent = scope;
        });

        modal.close();

    });
}