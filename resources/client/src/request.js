import { ref } from 'vue';
import { authApi } from './api.js';

/** One send path for a page's changes: busy flag, the API's message, and 422 field errors under their fields. */
export function useRequest() {
    const error = ref('');
    const notice = ref('');
    const fieldErrors = ref({});
    const isBusy = ref(false);

    function clearMessages() {
        error.value = '';
        notice.value = '';
        fieldErrors.value = {};
    }

    /** The response JSON, or null after showing why it failed. */
    async function send(path, request = {}) {
        isBusy.value = true;
        clearMessages();

        try {
            const json = await authApi(path, request);
            notice.value = request.method && request.method !== 'GET' ? json.message : '';

            return json;
        } catch (failure) {
            // Only a 422 carries field errors; a 403 / 409 / 429 message is shown as it is.
            const isFieldError = failure.status === 422 && failure.errors;
            error.value = isFieldError ? 'Please check the highlighted fields.' : failure.message;
            fieldErrors.value = isFieldError ? failure.errors : {};

            return null;
        } finally {
            isBusy.value = false;
        }
    }

    return { error, notice, fieldErrors, isBusy, send, clearMessages };
}

/** "12.500" → "12.5", "3.000" → "3". */
export function formatQuantity(value) {
    return String(Number(value ?? 0));
}

/** "1234.5" → "₹1,234.50". */
export function formatMoney(value) {
    return Number(value ?? 0).toLocaleString('en-IN', { style: 'currency', currency: 'INR' });
}

/** Today as YYYY-MM-DD in the browser's time zone. */
export function today() {
    const now = new Date();
    now.setMinutes(now.getMinutes() - now.getTimezoneOffset());

    return now.toISOString().slice(0, 10);
}
