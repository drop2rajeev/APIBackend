import { shallowRef, watch } from 'vue';
import { authApi, session } from './api.js';

// The owner's businesses, shared by the shell and every page: one GET per session, reloaded after a change.
export const businesses = shallowRef(null);
let loading = null;

/** The list from the API once; pass force after adding or editing a business. */
export function loadBusinesses(force = false) {
    if (force || (!businesses.value && !loading)) {
        loading = authApi('/v1/client/businesses')
            .then((json) => (businesses.value = json.data))
            .finally(() => (loading = null));
    }

    return loading ?? Promise.resolve(businesses.value);
}

// A sign-out clears it, so the next person never sees the last one's list (token refreshes keep it).
watch(session, (current) => {
    if (!current) {
        businesses.value = null;
    }
});

/** How each subscription status reads on every page. */
export const PLAN_LABELS = {
    trial: 'Free trial',
    active: 'Active plan',
    expired: 'Expired',
    awaiting_plan: 'No plan yet',
};

/** "9 Jan 2027" in the browser's locale. */
export function formatDate(iso) {
    return new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
}

/** "Sharma Medicals" → "SM", shown when a business has no logo. */
export function initialsOf(name) {
    const words = (name ?? '').split(' ').filter(Boolean).slice(0, 2);

    return words.map((word) => word[0].toUpperCase()).join('');
}
