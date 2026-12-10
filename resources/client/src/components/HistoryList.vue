<script setup>
import { ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from './AppAlert.vue';

const props = defineProps({
    path: { type: String, required: true },
});

const route = useRoute();
const router = useRouter();

const rows = ref([]);
const actions = ref([]);
const nextBeforeId = ref(null);
const error = ref('');
const isLoading = ref(false);

/** "billing_state_code" → "Billing state code". */
function fieldLabel(key) {
    const words = key.replace(/_id$/, '').replaceAll('_', ' ');

    return words.charAt(0).toUpperCase() + words.slice(1);
}

function shown(value) {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    return typeof value === 'object' ? JSON.stringify(value) : String(value);
}

/** Each changed field as "Name: old → new", or "Email: value" for a detail of the action. */
function detailsOf(row) {
    return Object.entries(row.changed_values ?? {}).map(([key, value]) => {
        const isChange = value !== null && typeof value === 'object' && 'old' in value && 'new' in value;
        const text = isChange ? `${shown(value.old)} → ${shown(value.new)}` : shown(value);

        return { key, label: fieldLabel(key), text };
    });
}

function formatTime(iso) {
    return new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

/** First page, or the next one after the last row shown. */
async function load(isMore = false) {
    isLoading.value = true;
    error.value = '';

    const query = new URLSearchParams();
    if (route.query.action) {
        query.set('action', route.query.action);
    }
    if (isMore && nextBeforeId.value) {
        query.set('before_id', nextBeforeId.value);
    }

    try {
        const json = await authApi(`${props.path}?${query}`);
        rows.value = isMore ? [...rows.value, ...json.data] : json.data;
        actions.value = json.meta?.actions ?? actions.value;
        nextBeforeId.value = json.meta?.next_before_id ?? null;
    } catch (failure) {
        error.value = failure.message;
    } finally {
        isLoading.value = false;
    }
}

function filterBy(action) {
    router.replace({ query: { ...route.query, action: action || undefined } });
}

// A new business or a new filter starts from the newest row again.
watch(() => [props.path, route.query.action], () => load(), { immediate: true });
</script>

<template>
    <div class="card">
        <div class="card-head">
            <h2>History</h2>
            <select
                :value="route.query.action ?? ''"
                aria-label="Filter by action"
                style="width: auto"
                @change="filterBy($event.target.value)"
            >
                <option value="">All changes</option>
                <option v-for="action in actions" :key="action.value" :value="action.value">{{ action.label }}</option>
            </select>
        </div>

        <AppAlert :message="error" />

        <div class="list">
            <div v-for="row in rows" :key="row.log_id" class="list-item" style="align-items: flex-start">
                <div class="grow" style="flex: 1">
                    <div class="t-main">{{ row.action_label }}</div>
                    <div v-for="detail in detailsOf(row)" :key="detail.key" class="t-sub">
                        {{ detail.label }}: {{ detail.text }}
                    </div>
                </div>
                <div class="t-sub" style="text-align: right; white-space: nowrap">
                    <div>{{ row.user?.name ?? 'System' }}</div>
                    <div>{{ formatTime(row.created_at) }}</div>
                </div>
            </div>
        </div>

        <p v-if="!isLoading && rows.length === 0 && !error" class="muted mt">No changes recorded yet.</p>

        <div v-if="nextBeforeId" class="row mt" style="justify-content: center">
            <button type="button" class="btn sm" :disabled="isLoading" @click="load(true)">
                {{ isLoading ? 'Loading…' : 'Show older' }}
            </button>
        </div>
    </div>
</template>
