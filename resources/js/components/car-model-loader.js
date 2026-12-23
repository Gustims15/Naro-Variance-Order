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
            new Option('Semua CarLane', 'all')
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

    function validateResponse(payload, carmakerId) {

        if (!Array.isArray(payload?.data)) {
            throw new Error('Invalid CarLane response.');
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
                throw new Error('Invalid CarLane data.');
            }

            if (
                carmakerId !== 'all' &&
                String(model.customer_id) !== carmakerId
            ) {
                throw new Error('CarLane CarMaker mismatch.');
            }

            ids.add(model.id);
        }

        return payload.data;
    }

    async function load(
        carmakerId = 'all',
        selectedModelId = 'all'
    ) {

        carmakerId = String(carmakerId);
        selectedModelId = String(selectedModelId);

        cancel();

        const sequence = requestSequence;
        const controller = new AbortController();

        requestController = controller;

        resetOptions();

        setState(
            'loading',
            'Memuat CarLane...'
        );

        const timeout = setTimeout(
            () => controller.abort(),
            15000
        );

        try {

            if (!sourceUrl) {
                throw new Error('CarLane endpoint unavailable.');
            }

            const url = new URL(
                sourceUrl,
                window.location.origin
            );

            if (url.origin !== window.location.origin) {
                throw new Error('Invalid CarLane endpoint.');
            }

            if (carmakerId !== 'all') {
                url.searchParams.set(
                    'customer_id',
                    carmakerId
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
                throw new Error('CarLane request timed out.');
            }

            const models = validateResponse(
                payload,
                carmakerId
            );

            const fragment =
                document.createDocumentFragment();

            for (const model of models) {

                const label = carmakerId === 'all'
                    ? `${model.name} — ${model.customer_name}`
                    : model.name;

                const option = new Option(label, String(model.id));
                option.dataset.name = model.name;
                fragment.appendChild(option);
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
                    'CarLane sebelumnya tidak tersedia. Silakan periksa kembali pilihan.'
                );

            } else if (models.length === 0) {

                setState(
                    'empty',
                    'Belum ada CarLane yang tersedia.'
                );

            } else {

                setState(
                    'ready',
                    `${models.length} CarLane tersedia.`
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
                    ? 'Waktu memuat CarLane habis. Silakan coba kembali.'
                    : 'Gagal memuat CarLane. Silakan coba kembali.'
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
