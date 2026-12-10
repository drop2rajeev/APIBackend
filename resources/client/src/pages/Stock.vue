<script setup>
import { computed, inject, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import MovementList from '../components/MovementList.vue';
import StockMoveModal from '../components/StockMoveModal.vue';
import { formatMoney, formatQuantity } from '../request.js';

const TABS = [
    ['warehouse', 'By warehouse'],
    ['ledger', 'Ledger'],
];

const STATES = [
    ['', 'All'],
    ['low', 'Low'],
    ['out', 'Out'],
];

const route = useRoute();
const router = useRouter();
const { currentBusiness, access, can } = inject('shell');

const rows = ref([]);
const warehouses = ref([]);
const hasMore = ref(false);
const error = ref('');
const notice = ref('');
const isLoading = ref(false);
const stockMode = ref(null);
const reloadKey = ref(0);
const search = ref(route.query.q ?? '');

const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const tab = computed(() => (route.query.tab === 'ledger' ? 'ledger' : 'warehouse'));
const page = computed(() => Number(route.query.page ?? 1));
const canSeeMoney = computed(() => Boolean(access.value?.money));

function setQuery(changes) {
    router.replace({ query: { ...route.query, page: undefined, ...changes } });
}

async function load() {
    if (!businessId.value) {
        return;
    }

    isLoading.value = true;
    error.value = '';

    const query = new URLSearchParams();
    const filters = { q: route.query.q, warehouse_id: route.query.wh, state: route.query.state, page: route.query.page };
    for (const [key, value] of Object.entries(filters)) {
        if (value) {
            query.set(key, value);
        }
    }

    try {
        const json = await authApi(`/v1/client/businesses/${businessId.value}/stock?${query}`);
        rows.value = json.data;
        hasMore.value = json.meta?.has_more ?? false;
        warehouses.value = json.meta?.warehouses ?? [];
    } catch (failure) {
        error.value = failure.message;
    } finally {
        isLoading.value = false;
    }
}

let searchTimer = null;
function onSearch(isNow = false) {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => setQuery({ q: search.value.trim() || undefined }), isNow ? 0 : 350);
}

function onStockSaved(message) {
    stockMode.value = null;
    notice.value = message;
    reloadKey.value += 1;
    load();
}

function openProduct(productId) {
    router.push({ path: '/product', query: { business: businessId.value, id: productId, tab: 'stock' } });
}

watch(() => [businessId.value, route.query.q, route.query.wh, route.query.state, route.query.page], load, { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Stock</h1>
            <div class="sub">{{ currentBusiness?.name ?? '…' }} · quantities per warehouse and every movement</div>
        </div>
        <div class="actions">
            <button v-if="can('stock', 'edit')" type="button" class="btn" @click="stockMode = 'opening'"><AppIcon name="plus" />Opening stock</button>
            <button v-if="can('stock', 'approve')" type="button" class="btn" @click="stockMode = 'adjust'">Adjust stock</button>
        </div>
    </div>

    <div class="tabs" role="tablist">
        <button
            v-for="[key, label] in TABS"
            :key="key"
            type="button"
            role="tab"
            :aria-selected="tab === key"
            :class="{ active: tab === key }"
            @click="router.replace({ query: { business: route.query.business, tab: key === 'warehouse' ? undefined : key } })"
        >
            {{ label }}
        </button>
    </div>

    <AppAlert :message="error" />
    <div v-if="notice" class="alert ok"><AppIcon name="check" /><div class="grow">{{ notice }}</div></div>

    <MovementList
        v-if="tab === 'ledger' && businessId"
        :business-id="businessId"
        :warehouses="warehouses"
        :can-see-money="canSeeMoney"
        :reload-key="reloadKey"
    />

    <div v-else class="card flush">
        <div class="toolbar">
            <div class="grow">
                <input
                    v-model="search"
                    type="search"
                    placeholder="Name, SKU or scan a barcode…"
                    aria-label="Search stock"
                    @input="onSearch()"
                    @keydown.enter.prevent="onSearch(true)"
                >
            </div>
            <select v-if="warehouses.length > 1" :value="route.query.wh ?? ''" aria-label="Warehouse" style="width: auto" @change="setQuery({ wh: $event.target.value || undefined })">
                <option value="">All warehouses</option>
                <option v-for="warehouse in warehouses" :key="warehouse.warehouse_id" :value="warehouse.warehouse_id">{{ warehouse.name }}</option>
            </select>
            <div class="seg" role="radiogroup" aria-label="Stock state">
                <button
                    v-for="[key, label] in STATES"
                    :key="key"
                    type="button"
                    role="radio"
                    :aria-checked="(route.query.state ?? '') === key"
                    :class="{ active: (route.query.state ?? '') === key }"
                    @click="setQuery({ state: key || undefined })"
                >
                    {{ label }}
                </button>
            </div>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Warehouse</th>
                        <th class="num">On hand</th>
                        <th class="num">Warn at</th>
                        <th v-if="canSeeMoney" class="num">Cost</th>
                        <th v-if="canSeeMoney" class="num">Value</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.stock_id" style="cursor: pointer" @click="openProduct(row.product_id)">
                        <td>
                            <div class="t-main">{{ row.name }}</div>
                            <div class="t-sub">{{ row.sku ?? '' }}</div>
                        </td>
                        <td>{{ row.warehouse_name }}</td>
                        <td class="num">{{ formatQuantity(row.quantity) }} {{ row.unit }}</td>
                        <td class="num">{{ formatQuantity(row.low_stock_quantity) }}</td>
                        <td v-if="canSeeMoney" class="num">{{ formatMoney(row.cost_price) }}</td>
                        <td v-if="canSeeMoney" class="num">{{ formatMoney(row.stock_value) }}</td>
                        <td>
                            <span v-if="Number(row.quantity) <= 0" class="badge">Out</span>
                            <span v-else-if="row.is_low_stock" class="badge warn">Low</span>
                            <span v-else class="badge ok">In stock</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p v-if="!isLoading && rows.length === 0 && !error" class="muted" style="padding: 16px">Nothing to show for these filters.</p>

        <div v-if="page > 1 || hasMore" class="row" style="justify-content: center; padding: 12px">
            <button type="button" class="btn sm" :disabled="page <= 1 || isLoading" @click="setQuery({ page: page - 1 > 1 ? page - 1 : undefined })">Previous</button>
            <span class="t-sub">Page {{ page }}</span>
            <button type="button" class="btn sm" :disabled="!hasMore || isLoading" @click="setQuery({ page: page + 1 })">Next</button>
        </div>
    </div>

    <StockMoveModal
        v-if="stockMode && businessId"
        :business-id="businessId"
        :mode="stockMode"
        :warehouses="warehouses"
        :can-see-money="canSeeMoney"
        @saved="onStockSaved"
        @close="stockMode = null"
    />
</template>
