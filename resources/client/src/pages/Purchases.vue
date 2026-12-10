<script setup>
import { computed, inject, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import { formatMoney } from '../request.js';

const STATUSES = [
    ['', 'All'],
    ['draft', 'Drafts'],
    ['received', 'Received'],
    ['cancelled', 'Cancelled'],
];

const STATUS_BADGES = { draft: ['warn', 'Draft'], received: ['ok', 'Received'], cancelled: ['', 'Cancelled'] };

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
    const filters = { q: route.query.q, status: route.query.status, month: route.query.month, before_id: isMore ? nextBeforeId.value : null };
    for (const [key, value] of Object.entries(filters)) {
        if (value) {
            query.set(key, value);
        }
    }

    try {
        const json = await authApi(`/v1/client/businesses/${businessId.value}/purchases?${query}`);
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

function openPurchase(purchaseId) {
    router.push({ path: '/purchase', query: { business: businessId.value, id: purchaseId } });
}

watch(() => [businessId.value, route.query.q, route.query.status, route.query.month], () => load(), { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Purchases</h1>
            <div class="sub">{{ currentBusiness?.name ?? '…' }} · goods bought from vendors; receiving brings them into stock</div>
        </div>
        <div v-if="can('purchases', 'edit')" class="actions">
            <RouterLink class="btn primary" :to="{ path: '/purchase', query: { business: businessId } }"><AppIcon name="plus" />New purchase</RouterLink>
        </div>
    </div>

    <AppAlert :message="error" />

    <div class="card flush">
        <div class="toolbar">
            <div class="grow">
                <input v-model="search" type="search" placeholder="Purchase no. or vendor bill no.…" aria-label="Search purchases" @input="onSearch">
            </div>
            <input :value="route.query.month ?? ''" type="month" aria-label="Month" style="width: auto" @change="setQuery({ month: $event.target.value || undefined })">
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
                        <th>Purchase</th>
                        <th>Date</th>
                        <th>Vendor</th>
                        <th>Warehouse</th>
                        <th v-if="canSeeMoney" class="num">Total</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.purchase_id" style="cursor: pointer" @click="openPurchase(row.purchase_id)">
                        <td>
                            <div class="t-main mono">{{ row.purchase_no ?? 'Draft' }}</div>
                            <div v-if="row.supplier_invoice_no" class="t-sub">Bill {{ row.supplier_invoice_no }}</div>
                        </td>
                        <td class="nowrap">{{ row.purchase_date }}</td>
                        <td>{{ row.vendor_name }}</td>
                        <td>{{ row.warehouse_name }}</td>
                        <td v-if="canSeeMoney" class="num">{{ formatMoney(row.grand_total) }}</td>
                        <td><span :class="['badge', STATUS_BADGES[row.status]?.[0]]">{{ STATUS_BADGES[row.status]?.[1] ?? row.status }}</span></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p v-if="!isLoading && rows.length === 0 && !error" class="muted" style="padding: 16px">No purchases yet.</p>

        <div v-if="nextBeforeId" class="row" style="justify-content: center; padding: 12px">
            <button type="button" class="btn sm" :disabled="isLoading" @click="load(true)">{{ isLoading ? 'Loading…' : 'Show older' }}</button>
        </div>
    </div>
</template>
