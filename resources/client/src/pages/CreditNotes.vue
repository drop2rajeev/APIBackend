<script setup>
import { computed, inject, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import { formatMoney, today, useRequest } from '../request.js';

const STATUS_BADGES = { open: ['ok', 'Open'], used: ['', 'Used'], expired: ['warn', 'Expired'], cancelled: ['', 'Cancelled'] };

const route = useRoute();
const router = useRouter();
const { currentBusiness, can } = inject('shell');
const { error, notice, fieldErrors, isBusy, send } = useRequest();

const rows = ref([]);
const nextBeforeId = ref(null);
const isLoading = ref(false);
const isGiving = ref(false);
const customerSearch = ref('');
const customerMatches = ref([]);
const form = reactive({ party: null, amount: '', expires_on: '', remarks: '' });

const businessId = computed(() => currentBusiness.value?.business_id ?? null);

function setQuery(changes) {
    router.replace({ query: { ...route.query, ...changes } });
}

async function load(isMore = false) {
    if (!businessId.value) {
        return;
    }

    isLoading.value = true;
    const query = new URLSearchParams();
    const filters = { q: route.query.q, status: route.query.status, source: route.query.source, before_id: isMore ? nextBeforeId.value : null };
    for (const [key, value] of Object.entries(filters)) {
        if (value) {
            query.set(key, value);
        }
    }

    try {
        const json = await authApi(`/v1/client/businesses/${businessId.value}/credit-notes?${query}`);
        rows.value = isMore ? [...rows.value, ...json.data] : json.data;
        nextBeforeId.value = json.meta?.next_before_id ?? null;
    } catch (failure) {
        error.value = failure.message;
    } finally {
        isLoading.value = false;
    }
}

async function findCustomers() {
    const query = customerSearch.value.trim();
    const json = query ? await authApi(`/v1/client/businesses/${businessId.value}/customers?q=${encodeURIComponent(query)}`).catch(() => null) : null;
    customerMatches.value = json?.data.slice(0, 8) ?? [];
}

async function give() {
    const json = await send(`/v1/client/businesses/${businessId.value}/credit-notes`, {
        method: 'POST',
        body: { party_id: form.party?.party_id ?? null, amount: form.amount, expires_on: form.expires_on || null, remarks: form.remarks || null },
    });
    if (json) {
        isGiving.value = false;
        Object.assign(form, { party: null, amount: '', expires_on: '', remarks: '' });
        await load();
        notice.value = json.message;
    }
}

watch(() => [businessId.value, route.query.q, route.query.status, route.query.source], () => load(), { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Credit notes</h1>
            <div class="sub">{{ currentBusiness?.name ?? '…' }} · store credit from returns or given by hand; spent at the counter</div>
        </div>
        <div v-if="can('orders', 'approve')" class="actions">
            <button type="button" class="btn primary" @click="isGiving = true"><AppIcon name="plus" />Give credit note</button>
        </div>
    </div>

    <AppAlert :message="error" />
    <div v-if="notice" class="alert ok"><AppIcon name="check" /><div class="grow">{{ notice }}</div></div>

    <div class="card flush">
        <div class="toolbar">
            <div class="grow">
                <input :value="route.query.q ?? ''" type="search" placeholder="Credit note no.…" aria-label="Search credit notes" @change="setQuery({ q: $event.target.value.trim() || undefined })">
            </div>
            <select :value="route.query.status ?? ''" aria-label="Status" style="width: auto" @change="setQuery({ status: $event.target.value || undefined })">
                <option value="">Any status</option>
                <option v-for="(badge, key) in STATUS_BADGES" :key="key" :value="key">{{ badge[1] }}</option>
            </select>
            <select :value="route.query.source ?? ''" aria-label="Source" style="width: auto" @change="setQuery({ source: $event.target.value || undefined })">
                <option value="">Returns and by hand</option>
                <option value="return">From returns</option>
                <option value="manual">By hand</option>
            </select>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Credit note</th>
                        <th>Date</th>
                        <th>Customer</th>
                        <th class="num">Amount</th>
                        <th class="num">Left</th>
                        <th>Last day</th>
                        <th>Status</th>
                        <th />
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.credit_note_id">
                        <td class="mono">{{ row.credit_note_no }} <span class="t-sub">{{ row.source === 'manual' ? 'by hand' : 'return' }}</span></td>
                        <td class="nowrap">{{ row.credit_note_date }}</td>
                        <td>{{ row.party_name }}</td>
                        <td class="num">{{ formatMoney(row.amount) }}</td>
                        <td class="num">{{ formatMoney(row.balance) }}</td>
                        <td>{{ row.expires_on ?? '—' }}</td>
                        <td><span :class="['badge', STATUS_BADGES[row.status]?.[0]]">{{ STATUS_BADGES[row.status]?.[1] }}</span></td>
                        <td class="num">
                            <RouterLink class="btn sm" :to="{ path: '/document', query: { business: businessId, type: 'credit-note', id: row.credit_note_id } }">Print</RouterLink>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p v-if="!isLoading && rows.length === 0 && !error" class="muted" style="padding: 16px">No credit notes for these filters.</p>

        <div v-if="nextBeforeId" class="row" style="justify-content: center; padding: 12px">
            <button type="button" class="btn sm" :disabled="isLoading" @click="load(true)">{{ isLoading ? 'Loading…' : 'Show older' }}</button>
        </div>
    </div>

    <div v-if="isGiving" class="modal-back" @click.self="isGiving = false">
        <form class="modal" role="dialog" aria-modal="true" aria-labelledby="give-title" style="width: min(480px, 100%)" novalidate @submit.prevent="give">
            <div class="row between">
                <h2 id="give-title">Give credit note</h2>
                <button type="button" class="btn sm ghost" aria-label="Close" @click="isGiving = false">✕</button>
            </div>
            <div class="form-grid mt">
                <div :class="['field', 'full', { err: fieldErrors.party_id }]">
                    <label for="give-customer">Customer</label>
                    <div v-if="form.party" class="row">
                        <b class="grow">{{ form.party.name }}</b>
                        <button type="button" class="btn sm ghost" @click="form.party = null">Change</button>
                    </div>
                    <template v-else>
                        <input id="give-customer" v-model="customerSearch" type="search" placeholder="Name or mobile…" @input="findCustomers">
                        <div class="list">
                            <button v-for="match in customerMatches" :key="match.party_id" type="button" class="list-item" style="width: 100%; text-align: left" @click="form.party = match; customerMatches = []">
                                {{ match.name }} <span class="t-sub">{{ match.phone ?? '' }}</span>
                            </button>
                        </div>
                    </template>
                    <div v-if="fieldErrors.party_id" class="hint">{{ fieldErrors.party_id[0] }}</div>
                </div>
                <div :class="['field', { err: fieldErrors.amount }]">
                    <label for="give-amount">Amount</label>
                    <input id="give-amount" v-model="form.amount" type="number" min="0.01" step="0.01">
                    <div v-if="fieldErrors.amount" class="hint">{{ fieldErrors.amount[0] }}</div>
                </div>
                <div :class="['field', { err: fieldErrors.expires_on }]">
                    <label for="give-expiry">Last day <span class="faint">(optional)</span></label>
                    <input id="give-expiry" v-model="form.expires_on" type="date" :min="today()">
                </div>
                <div class="field full">
                    <label for="give-remarks">Why <span class="faint">(optional)</span></label>
                    <input id="give-remarks" v-model="form.remarks" maxlength="255">
                </div>
            </div>
            <div class="row mt" style="justify-content: flex-end">
                <button type="button" class="btn" :disabled="isBusy" @click="isGiving = false">Cancel</button>
                <button type="submit" class="btn primary" :disabled="isBusy">Give credit note</button>
            </div>
        </form>
    </div>
</template>
