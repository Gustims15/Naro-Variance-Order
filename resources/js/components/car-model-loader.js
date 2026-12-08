export function createCarModelLoader({
    select,
    status,
    onStateChange = () => {},
}) {

    const sourceUrl = select.dataset.sourceUrl;

    let requestController = null;
    let requestSequence = 0;
    let state = 'idle';

    function setState(nextState, message) {

        state = nextState;

        status.textContent = message;
        status.dataset.state = nextState;

        select.setAttribute(
            'aria-busy',
            String(nextState === 'loading')
        );

        onStateChange(nextState);
    }

    function resetOptions() {

        select.replaceChildren(
            new Option('Semua Model Type', 'all')
        );

        select.value = 'all';
        select.disabled = true;
    }

    function cancel() {

        requestSequence++;

        if (requestController) {
            requestController.abort();
            requestController = null;
        }

        if (state === 'loading') {
            setState('idle', '');
        }
    }

    function validateResponse(payload, customerId) {

        if (!Array.isArray(payload?.data)) {
            throw new Error('Invalid Car Model response.');
        }

        const ids = new Set();

        for (const model of payload.data) {

            if (
                !Number.isSafeInteger(model?.id) ||
                model.id <= 0 ||
                !Number.isSafeInteger(model.customer_id) ||
                model.customer_id <= 0 ||
                typeof model.name !== 'string' ||
                model.name.trim() === '' ||
                typeof model.customer_name !== 'string' ||
                ids.has(model.id)
            ) {
                throw new Error('Invalid Car Model data.');
            }

            if (
                customerId !== 'all' &&
                String(model.customer_id) !== customerId
            ) {
                throw new Error('Car Model Customer mismatch.');
            }

            ids.add(model.id);
        }

        return payload.data;
    }

    async function load(
        customerId = 'all',
        selectedModelId = 'all'
    ) {

        customerId = String(customerId);
        selectedModelId = String(selectedModelId);

        cancel();

        const sequence = requestSequence;
        const controller = new AbortController();

        requestController = controller;

        resetOptions();

        setState(
            'loading',
            'Memuat Model Type...'
        );

        const timeout = setTimeout(
            () => controller.abort(),
            15000
        );

        try {

            if (!sourceUrl) {
                throw new Error('Car Model endpoint unavailable.');
            }

            const url = new URL(
                sourceUrl,
                window.location.origin
            );

            if (url.origin !== window.location.origin) {
                throw new Error('Invalid Car Model endpoint.');
            }

            if (customerId !== 'all') {
                url.searchParams.set(
                    'customer_id',
                    customerId
                );
            } else {
                url.searchParams.delete('customer_id');
            }

            const response = await fetch(url, {
                method: 'GET',
                headers: {
                    Accept: 'application/json'
                },
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller.signal
            });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const payload = await response.json();

            if (sequence !== requestSequence) {
                return false;
            }

            if (controller.signal.aborted) {
                throw new Error('Car Model request timed out.');
            }

            const models = validateResponse(
                payload,
                customerId
            );

            const fragment =
                document.createDocumentFragment();

            for (const model of models) {

                const label = customerId === 'all'
                    ? `${model.name} — ${model.customer_name}`
                    : model.name;

                fragment.appendChild(
                    new Option(label, String(model.id))
                );
            }

            select.appendChild(fragment);

            const selectionExists =
                Array.from(select.options).some(
                    option =>
                        option.value === selectedModelId
                );

            select.value = selectionExists
                ? selectedModelId
                : 'all';

            select.disabled = models.length === 0;

            if (
                selectedModelId !== 'all' &&
                !selectionExists
            ) {

                setState(
                    'warning',
                    'Model Type sebelumnya tidak tersedia. Silakan periksa kembali pilihan.'
                );

            } else if (models.length === 0) {

                setState(
                    'empty',
                    'Belum ada Model Type yang tersedia.'
                );

            } else {

                setState(
                    'ready',
                    `${models.length} Model Type tersedia.`
                );
            }

            return true;

        } catch (error) {

            if (sequence !== requestSequence) {
                return false;
            }

            resetOptions();

            setState(
                'error',
                controller.signal.aborted
                    ? 'Waktu memuat Model Type habis. Silakan coba kembali.'
                    : 'Gagal memuat Model Type. Silakan coba kembali.'
            );

            return false;

        } finally {

            clearTimeout(timeout);

            if (sequence === requestSequence) {
                requestController = null;
            }
        }
    }

    return {
        load,
        cancel,
        getState: () => state,
        isLoading: () => state === 'loading',
        hasError: () => state === 'error',
    };
}
