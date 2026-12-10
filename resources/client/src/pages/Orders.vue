<script setup>
import { computed, inject, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import { formatMoney } from '../request.js';

const STATUSES = [
    ['', 'All'],
    ['draft', 'Held'],
    ['confirmed', 'Confirmed'],
    ['cancelled', 'Cancelled'],
];

const PAYMENT_BADGES = { unpaid: ['warn', 'Unpaid'], partial: ['warn', 'Part paid'], paid: ['ok', 'Paid'] };

const route = useRoute();
const router = useRouter();
const { currentBusiness, access, can } = inject('shell');

const rows = ref([]);
const nextBeforeId = ref(null);
const error = ref('');
const isLoading = ref(false);
const search = ref(route.query.q ?? '');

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
    const filters = { q: route.query.q, status: route.query.status, payment: route.query.payment, from: route.query.from, to: route.query.to, before_id: isMore ? nextBeforeId.value : null };
    for (const [key, value] of Object.entries(filters)) {
        if (value) {
            query.set(key, value);
        }
    }

    try {
        const json = await authApi(`/v1/client/businesses/${businessId.value}/orders?${query}`);
        rows.value = isMore ? [...rows.value, ...json.data] : json.data;
        nextBeforeId.value = json.meta?.next_before_id ?? null;
    } catch (failure) {
        error.value = failure.message;
    } finally {
        isLoading.value = false;
    }
}

let searchTimer = null;
function onSearch() {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => setQuery({ q: search.value.trim() || undefined }), 350);
}

/** A held bill opens on the counter; any other order opens its page. */
function openOrder(row) {
    const path = row.status === 'draft' ? '/sale' : '/order';
    router.push({ path, query: { business: businessId.value, id: row.order_id } });
}

watch(() => [businessId.value, route.query.q, route.query.status, route.query.payment, route.query.from, route.query.to], () => load(), { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Orders</h1>
            <div class="sub">{{ currentBusiness?.name ?? '…' }} · sales and held bills; the customer name is as at order time</div>
        </div>
        <div v-if="can('sales', 'edit')" class="actions">
            <RouterLink class="btn primary" :to="{ path: '/sale', query: { business: businessId } }"><AppIcon name="plus" />New sale</RouterLink>
        </div>
    </div>

    <AppAlert :message="error" />

    <div class="card flush">
        <div class="toolbar">
            <div class="grow">
                <input v-model="search" type="search" placeholder="Order no. or hold label…" aria-label="Search orders" @input="onSearch">
            </div>
            <select :value="route.query.payment ?? ''" aria-label="Payment" style="width: auto" @change="setQuery({ payment: $event.target.value || undefined })">
                <option value="">Any payment</option>
                <option value="unpaid">Unpaid</option>
                <option value="partial">Part paid</option>
                <option value="paid">Paid</option>
            </select>
            <input :value="route.query.from ?? ''" type="date" aria-label="From" style="width: auto" @change="setQuery({ from: $event.target.value || undefined })">
            <input :value="route.query.to ?? ''" type="date" aria-label="To" style="width: auto" @change="setQuery({ to: $event.target.value || undefined })">
            <div class="seg" role="radiogroup" aria-label="Status">
                <button
                    v-for="[key, label] in STATUSES"
                    :key="key"
                    type="button"
                    role="radio"
                    :aria-checked="(route.query.status ?? '') === key"
                    :class="{ active: (route.query.status ?? '') === key }"
                    @click="setQuery({ status: key || undefined })"
                >
                    {{ label }}
                </button>
            </div>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Date</th>
                        <th>Customer</th>
                        <th class="num">Total</th>
                        <th v-if="canSeeMoney" class="num">Margin</th>
                        <th>Payment</th>
                        <th>By</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.order_id" style="cursor: pointer" @click="openOrder(row)">
                        <td>
                            <div class="t-main mono">{{ row.order_no ?? (row.status === 'draft' ? 'Held' : '—') }}</div>
                            <div v-if="row.hold_label" class="t-sub">{{ row.hold_label }}</div>
                            <span v-if="row.status === 'cancelled'" class="badge">Cancelled</span>
                        </td>
                        <td class="nowrap">{{ row.order_date }}</td>
                        <td>{{ row.customer_name }}</td>
                        <td class="num">{{ formatMoney(row.grand_total) }}</td>
                        <td v-if="canSeeMoney" class="num">{{ row.margin === null ? '—' : formatMoney(row.margin) }}</td>
                        <td>
                            <span v-if="row.status === 'confirmed'" :class="['badge', PAYMENT_BADGES[row.payment_status]?.[0]]">{{ PAYMENT_BADGES[row.payment_status]?.[1] }}</span>
                        </td>
                        <td>{{ row.user?.name ?? '—' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p v-if="!isLoading && rows.length === 0 && !error" class="muted" style="padding: 16px">No orders for these filters.</p>

        <div v-if="nextBeforeId" class="row" style="justify-content: center; padding: 12px">
            <button type="button" class="btn sm" :disabled="isLoading" @click="load(true)">{{ isLoading ? 'Loading…' : 'Show older' }}</button>
        </div>
    </div>
</template>
