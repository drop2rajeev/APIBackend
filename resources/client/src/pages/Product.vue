<script setup>
import { computed, inject, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import ConfirmModal from '../components/ConfirmModal.vue';
import HistoryList from '../components/HistoryList.vue';
import MovementList from '../components/MovementList.vue';
import ProductForm from '../components/ProductForm.vue';
import StockMoveModal from '../components/StockMoveModal.vue';
import { formatMoney, formatQuantity, useRequest } from '../request.js';

const TABS = [
    ['overview', 'Overview'],
    ['stock', 'Stock'],
    ['movements', 'Movements'],
    ['history', 'History'],
];

const route = useRoute();
const router = useRouter();
const { currentBusiness, isOwner, access, can } = inject('shell');
const { error, notice, isBusy, send } = useRequest();

const product = ref(null);
const categories = ref([]);
const lowLevels = ref({});
const isEditing = ref(false);
const isConfirmingDelete = ref(false);
const stockMode = ref(null);
const reloadKey = ref(0);

const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const productId = computed(() => Number(route.query.id) || null);
const basePath = computed(() => `/v1/client/businesses/${businessId.value}/products/${productId.value}`);
const canSeeMoney = computed(() => Boolean(access.value?.money));
const canEdit = computed(() => can('products', 'edit'));

// Movements need Stock = view; History is the owner's and the partners' (the API checks the same).
const tabs = computed(() => TABS.filter(([key]) => {
    if (key === 'movements') {
        return can('stock', 'view');
    }
    if (key === 'history') {
        return isOwner.value || access.value?.role === 'partner';
    }

    return true;
}));

const tab = computed(() => (tabs.value.some(([key]) => key === route.query.tab) ? route.query.tab : 'overview'));
const warehouses = computed(() => (product.value?.stocks ?? []).map((stock) => ({ warehouse_id: stock.warehouse_id, name: stock.warehouse_name })));

async function load() {
    if (!businessId.value || !productId.value) {
        return;
    }

    const json = await send(basePath.value);
    if (!json) {
        return;
    }

    product.value = json.data;
    lowLevels.value = Object.fromEntries(json.data.stocks.map((stock) => [stock.stock_id, Number(stock.low_stock_quantity)]));
    reloadKey.value += 1;
}

async function openEditor() {
    const json = await authApi(`/v1/client/businesses/${businessId.value}/categories`).catch(() => null);
    categories.value = json?.data ?? [];
    isEditing.value = true;
}

function onSaved(saved, message) {
    isEditing.value = false;
    product.value = saved;
    notice.value = message;
}

async function generateBarcode() {
    if (await send(`${basePath.value}/barcode`, { method: 'POST' })) {
        load();
    }
}

async function deleteProduct() {
    const json = await send(basePath.value, { method: 'DELETE' });
    isConfirmingDelete.value = false;
    if (json) {
        router.replace({ path: '/products', query: { business: businessId.value } });
    }
}

async function saveLowLevel(stock) {
    const path = `/v1/client/businesses/${businessId.value}/stock/${stock.stock_id}`;
    if (await send(path, { method: 'PATCH', body: { low_stock_quantity: lowLevels.value[stock.stock_id] } })) {
        load();
    }
}

function onStockSaved(message) {
    stockMode.value = null;
    load().then(() => (notice.value = message));
}

function openTab(key) {
    router.replace({ query: { ...route.query, tab: key === 'overview' ? undefined : key } });
}

watch(() => [businessId.value, productId.value], load, { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <div class="crumbs">
                <RouterLink :to="{ path: '/products', query: { business: businessId } }">Products</RouterLink>
            </div>
            <h1>{{ product?.name ?? '…' }}</h1>
            <div v-if="product" class="sub">
                {{ product.category_name ?? 'No category' }} · {{ formatQuantity(product.total_stock_quantity) }} {{ product.unit }} in stock
                <span v-if="!product.is_active" class="badge">Inactive</span>
            </div>
        </div>
        <div v-if="product" class="actions">
            <button v-if="canEdit" type="button" class="btn" @click="openEditor"><AppIcon name="settings" />Edit</button>
            <button v-if="can('products', 'approve')" type="button" class="btn danger" @click="isConfirmingDelete = true">Delete</button>
        </div>
    </div>

    <div class="tabs" role="tablist">
        <button
            v-for="[key, label] in tabs"
            :key="key"
            type="button"
            role="tab"
            :aria-selected="tab === key"
            :class="{ active: tab === key }"
            @click="openTab(key)"
        >
            {{ label }}
        </button>
    </div>

    <AppAlert :message="error" />
    <div v-if="notice" class="alert ok"><AppIcon name="check" /><div class="grow">{{ notice }}</div></div>

    <section v-if="product && tab === 'overview'" class="grid g-side">
        <div class="card">
            <div class="card-head"><h2>Details</h2></div>
            <dl class="dl">
                <dt>SKU</dt>
                <dd>{{ product.sku ?? '—' }}</dd>
                <dt>Barcode</dt>
                <dd>
                    <span class="mono">{{ product.barcode ?? '—' }}</span>
                    <button v-if="!product.barcode && canEdit" type="button" class="btn sm" :disabled="isBusy" @click="generateBarcode">
                        Generate in-store barcode
                    </button>
                </dd>
                <dt>HSN code</dt>
                <dd>{{ product.hsn_code ?? '—' }}</dd>
                <dt>Selling price</dt>
                <dd>{{ formatMoney(product.sale_price) }} <span class="t-sub">incl. {{ Number(product.tax_rate) }}% GST</span></dd>
                <dt>MRP</dt>
                <dd>{{ product.mrp ? formatMoney(product.mrp) : '—' }}</dd>
                <dt>Batches</dt>
                <dd>{{ product.track_batch ? 'Batch number and expiry tracked' : 'Not tracked' }}</dd>
            </dl>
        </div>

        <div v-if="canSeeMoney" class="card">
            <div class="card-head">
                <h2>Cost &amp; margin</h2>
                <span class="owner-mark"><AppIcon name="lock" />Money</span>
            </div>
            <dl class="dl">
                <dt>Real cost</dt>
                <dd>{{ formatMoney(product.cost_price) }} <span class="t-sub">weighted average of stock received</span></dd>
                <dt>Margin</dt>
                <dd :class="{ down: product.margin_percent < 0 }">{{ product.margin_percent === null ? '—' : `${product.margin_percent}%` }}</dd>
                <dt>Stock value</dt>
                <dd>{{ formatMoney(product.stock_value) }}</dd>
            </dl>
        </div>
    </section>

    <section v-else-if="product && tab === 'stock'">
        <div class="row" style="justify-content: flex-end; margin-bottom: 12px">
            <button v-if="can('stock', 'edit')" type="button" class="btn" @click="stockMode = 'opening'"><AppIcon name="plus" />Opening stock</button>
            <button v-if="can('stock', 'approve')" type="button" class="btn" @click="stockMode = 'adjust'">Adjust stock</button>
        </div>

        <div class="card flush">
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Warehouse</th>
                            <th class="num">On hand</th>
                            <th class="num">Warn at</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="stock in product.stocks" :key="stock.stock_id">
                            <td>{{ stock.warehouse_name }}</td>
                            <td class="num">{{ formatQuantity(stock.quantity) }} {{ product.unit }}</td>
                            <td class="num">
                                <form v-if="can('stock', 'edit')" class="row" style="justify-content: flex-end; flex-wrap: nowrap" @submit.prevent="saveLowLevel(stock)">
                                    <input v-model="lowLevels[stock.stock_id]" type="number" min="0" step="0.001" style="width: 100px" aria-label="Warn at">
                                    <button type="submit" class="btn sm" :disabled="isBusy">Save</button>
                                </form>
                                <template v-else>{{ formatQuantity(stock.low_stock_quantity) }}</template>
                            </td>
                            <td>
                                <span v-if="Number(stock.quantity) <= 0" class="badge">Out of stock</span>
                                <span v-else-if="stock.is_low_stock" class="badge warn">Low</span>
                                <span v-else class="badge ok">In stock</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div v-if="product.track_batch" class="card flush mt">
            <div class="card-head" style="padding: 16px 16px 0"><h2>Batches</h2></div>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Batch</th>
                            <th>Warehouse</th>
                            <th>Expiry</th>
                            <th class="num">Quantity</th>
                            <th class="num">MRP</th>
                            <th v-if="canSeeMoney" class="num">Unit cost</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="batch in product.batches" :key="batch.product_batch_id">
                            <td class="mono">{{ batch.batch_number }}</td>
                            <td>{{ batch.warehouse_name }}</td>
                            <td>{{ batch.expiry_date ?? '—' }}</td>
                            <td class="num">{{ formatQuantity(batch.quantity) }}</td>
                            <td class="num">{{ batch.mrp ? formatMoney(batch.mrp) : '—' }}</td>
                            <td v-if="canSeeMoney" class="num">{{ formatMoney(batch.unit_cost) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-if="product.batches.length === 0" class="muted" style="padding: 16px">No batch in stock.</p>
        </div>
    </section>

    <MovementList
        v-else-if="product && tab === 'movements'"
        :business-id="businessId"
        :product-id="product.product_id"
        :warehouses="warehouses"
        :can-see-money="canSeeMoney"
        :reload-key="reloadKey"
    />

    <HistoryList v-else-if="product && tab === 'history'" :path="`${basePath}/history`" />

    <ProductForm
        v-if="isEditing"
        :business-id="businessId"
        :product="product"
        :categories="categories"
        @saved="onSaved"
        @close="isEditing = false"
    />

    <StockMoveModal
        v-if="stockMode"
        :business-id="businessId"
        :mode="stockMode"
        :warehouses="warehouses"
        :product-id="product.product_id"
        :can-see-money="canSeeMoney"
        @saved="onStockSaved"
        @close="stockMode = null"
    />

    <ConfirmModal
        v-if="isConfirmingDelete"
        :title="`Delete ${product.name}?`"
        text="Only a product with no stock can be deleted. Its SKU and barcode become free for another product."
        action="Delete"
        :is-busy="isBusy"
        @confirm="deleteProduct"
        @cancel="isConfirmingDelete = false"
    />
</template>
