import { dashboardIdSelected } from './dashboard-presentation.js';

export function createCarModelLoader({ select, status, onStateChange = () => {} }) {
    const sourceUrl = select.dataset.sourceUrl;
    let requestController = null;
    let requestSequence = 0;

    function setState(state, message) {
        status.textContent = message;
        status.dataset.state = state;
        select.setAttribute('aria-busy', String(state === 'loading'));
        onStateChange(state);
    }

    function resetOptions() {
        select.replaceChildren(new Option('Pilih CarLane', ''));
        select.value = '';
        select.disabled = true;
    }

    function cancel() {
        requestSequence++;
        requestController?.abort();
        requestController = null;
    }

    function validateResponse(payload, carmakerId) {
        if (!Array.isArray(payload?.data)) throw new Error('Invalid CarLane response.');
        const ids = new Set();
        for (const model of payload.data) {
            if (!Number.isInteger(model?.id) || !dashboardIdSelected(String(model.id))
                || !Number.isInteger(model.customer_id) || String(model.customer_id) !== carmakerId
                || typeof model.name !== 'string' || model.name.trim() === '' || ids.has(model.id)) {
                throw new Error('Invalid CarLane data.');
            }
            ids.add(model.id);
        }
        return payload.data;
    }

    async function load(carmakerId, selectedModelId = '') {
        cancel();
        resetOptions();
        if (!dashboardIdSelected(carmakerId)) {
            setState('idle', 'Pilih CarMaker terlebih dahulu.');
            return false;
        }

        const sequence = requestSequence;
        const controller = new AbortController();
        requestController = controller;
        setState('loading', 'Memuat CarLane...');
        const timeout = setTimeout(() => controller.abort(), 15000);

        try {
            if (!sourceUrl) throw new Error('CarLane endpoint unavailable.');
            const url = new URL(sourceUrl, window.location.origin);
            if (url.origin !== window.location.origin) throw new Error('Invalid CarLane endpoint.');
            url.searchParams.set('customer_id', carmakerId);

            const response = await fetch(url, {
                method: 'GET', headers: { Accept: 'application/json' },
                credentials: 'same-origin', cache: 'no-store', signal: controller.signal
            });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const payload = await response.json();
            if (sequence !== requestSequence) return false;
            if (controller.signal.aborted) throw new Error('CarLane request timed out.');

            const models = validateResponse(payload, carmakerId);
            const fragment = document.createDocumentFragment();
            for (const model of models) {
                fragment.appendChild(new Option(model.name, String(model.id)));
            }
            select.appendChild(fragment);

            const selectionExists = models.some(model => String(model.id) === selectedModelId);
            select.value = selectionExists ? selectedModelId : '';
            select.disabled = models.length === 0;

            if (selectedModelId && !selectionExists) {
                setState('warning', 'CarLane sebelumnya tidak tersedia. Silakan periksa kembali pilihan.');
            } else if (!models.length) {
                setState('empty', 'Belum ada CarLane yang tersedia.');
            } else {
                setState('ready', `${models.length} CarLane tersedia.`);
            }
            return true;
        } catch {
            if (sequence !== requestSequence) return false;
            resetOptions();
            setState('error', controller.signal.aborted
                ? 'Waktu memuat CarLane habis. Silakan coba kembali.'
                : 'Gagal memuat CarLane. Silakan coba kembali.');
            return false;
        } finally {
            clearTimeout(timeout);
            if (sequence === requestSequence) requestController = null;
        }
    }

    return { load, cancel };
}
