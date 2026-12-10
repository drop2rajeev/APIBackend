<script setup>
import { computed, inject, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import { formatMoney } from '../request.js';
import { RETURN_STATUSES } from '../returns.js';

const route = useRoute();
const router = useRouter();
const { currentBusiness, access } = inject('shell');

const rows = ref([]);
const nextBeforeId = ref(null);
const error = ref('');
const isLoading = ref(false);

const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const canSeeMoney = computed(() => Boolean(access.value?.money));

function setQuery(changes) {
    router.replace({ query: { ...route.query, ...changes } });
}

async function load(isMore = false) {
    if (!businessId.value) {
        return;
    }

    isLoading.value = true;
    error.value = '';

    const query = new URLSearchParams();
    const filters = { status: route.query.status, method: route.query.method, before_id: isMore ? nextBeforeId.value : null };
    for (const [key, value] of Object.entries(filters)) {
        if (value) {
            query.set(key, value);
        }
    }

    try {
        const json = await authApi(`/v1/client/businesses/${businessId.value}/returns?${query}`);
        rows.value = isMore ? [...rows.value, ...json.data] : json.data;
        nextBeforeId.value = json.meta?.next_before_id ?? null;
    } catch (failure) {
        error.value = failure.message;
    } finally {
        isLoading.value = false;
    }
}

watch(() => [businessId.value, route.query.status, route.query.method], () => load(), { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Returns</h1>
            <div class="sub">{{ currentBusiness?.name ?? '…' }} · requested → approved → received → refunded; start one from the order</div>
        </div>
    </div>

    <AppAlert :message="error" />

    <div class="card flush">
        <div class="toolbar">
            <div class="seg" role="radiogroup" aria-label="Status">
                <button type="button" role="radio" :aria-checked="!route.query.status" :class="{ active: !route.query.status }" @click="setQuery({ status: undefined })">All</button>
                <button
                    v-for="(status, key) in RETURN_STATUSES"
                    :key="key"
                    type="button"
                    role="radio"
                    :aria-checked="route.query.status === key"
                    :class="{ active: route.query.status === key }"
                    @click="setQuery({ status: key })"
                >
                    {{ status[1] }}
                </button>
            </div>
            <select :value="route.query.method ?? ''" aria-label="Refund method" style="width: auto" @change="setQuery({ method: $event.target.value || undefined })">
                <option value="">Any refund</option>
                <option value="cash">Cash</option>
                <option value="bank">Bank</option>
                <option value="credit_note">Credit note</option>
                <option value="account">On account</option>
            </select>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Return of</th>
                        <th>Date</th>
                        <th>Customer</th>
                        <th>Reason</th>
                        <th class="num">Value</th>
                        <th v-if="canSeeMoney" class="num">Cost back</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.order_id" style="cursor: pointer" @click="router.push({ path: '/return', query: { business: businessId, id: row.order_id } })">
                        <td class="mono">{{ row.sale_order_no }}</td>
                        <td class="nowrap">{{ row.order_date }}</td>
                        <td>{{ row.customer_name }}</td>
                        <td>{{ row.return_reason }}</td>
                        <td class="num">{{ formatMoney(row.grand_total) }}</td>
                        <td v-if="canSeeMoney" class="num">{{ formatMoney(row.cost_total) }}</td>
                        <td><span :class="['badge', RETURN_STATUSES[row.return_status]?.[0]]">{{ RETURN_STATUSES[row.return_status]?.[1] }}</span></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p v-if="!isLoading && rows.length === 0 && !error" class="muted" style="padding: 16px">No returns for these filters.</p>

        <div v-if="nextBeforeId" class="row" style="justify-content: center; padding: 12px">
            <button type="button" class="btn sm" :disabled="isLoading" @click="load(true)">{{ isLoading ? 'Loading…' : 'Show older' }}</button>
        </div>
    </div>
</template>
