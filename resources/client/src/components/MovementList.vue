<script setup>
import { ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import { formatMoney, formatQuantity } from '../request.js';
import AppAlert from './AppAlert.vue';

// The stock ledger, newest first; filters live in the URL (?mtype ?mwh ?from ?to), one product when productId is set.
const props = defineProps({
    businessId: { type: Number, required: true },
    productId: { type: Number, default: null },
    warehouses: { type: Array, default: () => [] },
    canSeeMoney: { type: Boolean, default: false },
    reloadKey: { type: Number, default: 0 },
});

const TYPES = [
    ['opening', 'Opening stock'],
    ['purchase', 'Purchase'],
    ['sale', 'Sale'],
    ['purchase_return', 'Purchase return'],
    ['sale_return', 'Sale return'],
    ['adjustment', 'Adjustment'],
    ['transfer_out', 'Transfer out'],
    ['transfer_in', 'Transfer in'],
];

const route = useRoute();
const router = useRouter();

const rows = ref([]);
const nextBeforeId = ref(null);
const error = ref('');
const isLoading = ref(false);

function setFilter(key, value) {
    router.replace({ query: { ...route.query, [key]: value || undefined } });
}

async function load(isMore = false) {
    isLoading.value = true;
    error.value = '';

    const query = new URLSearchParams();
    const filters = {
        product_id: props.productId,
        movement_type: route.query.mtype,
        warehouse_id: route.query.mwh,
        from: route.query.from,
        to: route.query.to,
        before_id: isMore ? nextBeforeId.value : null,
    };
    for (const [key, value] of Object.entries(filters)) {
        if (value) {
            query.set(key, value);
        }
    }

    try {
        const json = await authApi(`/v1/client/businesses/${props.businessId}/stock/movements?${query}`);
        rows.value = isMore ? [...rows.value, ...json.data] : json.data;
        nextBeforeId.value = json.meta?.next_before_id ?? null;
    } catch (failure) {
        error.value = failure.message;
    } finally {
        isLoading.value = false;
    }
}

function formatTime(iso) {
    return new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

watch(
    () => [props.businessId, props.productId, props.reloadKey, route.query.mtype, route.query.mwh, route.query.from, route.query.to],
    () => load(),
    { immediate: true },
);
</script>

<template>
    <div class="card flush">
        <div class="toolbar">
            <select :value="route.query.mtype ?? ''" aria-label="Movement type" style="width: auto" @change="setFilter('mtype', $event.target.value)">
                <option value="">All movements</option>
                <option v-for="[value, label] in TYPES" :key="value" :value="value">{{ label }}</option>
            </select>
            <select
                v-if="warehouses.length > 1"
                :value="route.query.mwh ?? ''"
                aria-label="Warehouse"
                style="width: auto"
                @change="setFilter('mwh', $event.target.value)"
            >
                <option value="">All warehouses</option>
                <option v-for="warehouse in warehouses" :key="warehouse.warehouse_id" :value="warehouse.warehouse_id">{{ warehouse.name }}</option>
            </select>
            <input :value="route.query.from ?? ''" type="date" aria-label="From" style="width: auto" @change="setFilter('from', $event.target.value)">
            <input :value="route.query.to ?? ''" type="date" aria-label="To" style="width: auto" @change="setFilter('to', $event.target.value)">
        </div>

        <AppAlert :message="error" />

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>When</th>
                        <th v-if="!productId">Product</th>
                        <th>Movement</th>
                        <th>Warehouse</th>
                        <th class="num">Change</th>
                        <th class="num">Balance</th>
                        <th v-if="canSeeMoney" class="num">Unit cost</th>
                        <th>By</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.stock_movement_id">
                        <td class="nowrap">{{ formatTime(row.created_at) }}</td>
                        <td v-if="!productId">
                            <div class="t-main">{{ row.product_name }}</div>
                            <div v-if="row.batch_number" class="t-sub">Batch {{ row.batch_number }}</div>
                        </td>
                        <td>
                            <div>{{ row.movement_label }}</div>
                            <div v-if="row.remarks" class="t-sub">{{ row.remarks }}</div>
                            <div v-if="productId && row.batch_number" class="t-sub">Batch {{ row.batch_number }}</div>
                        </td>
                        <td>{{ row.warehouse_name }}</td>
                        <td :class="['num', Number(row.quantity) < 0 ? 'down' : 'up']">
                            {{ Number(row.quantity) > 0 ? '+' : '' }}{{ formatQuantity(row.quantity) }} {{ row.unit }}
                        </td>
                        <td class="num">{{ formatQuantity(row.balance_quantity) }}</td>
                        <td v-if="canSeeMoney" class="num">{{ formatMoney(row.unit_cost) }}</td>
                        <td>{{ row.user?.name ?? 'System' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p v-if="!isLoading && rows.length === 0 && !error" class="muted mt" style="padding: 0 16px 16px">No stock movements yet.</p>

        <div v-if="nextBeforeId" class="row mt" style="justify-content: center; padding-bottom: 16px">
            <button type="button" class="btn sm" :disabled="isLoading" @click="load(true)">{{ isLoading ? 'Loading…' : 'Show older' }}</button>
        </div>
    </div>
</template>
