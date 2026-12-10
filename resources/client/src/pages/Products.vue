<script setup>
import { computed, inject, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import CategoryList from '../components/CategoryList.vue';
import ProductForm from '../components/ProductForm.vue';
import { formatMoney, formatQuantity } from '../request.js';

const TABS = [
    ['list', 'Products'],
    ['categories', 'Categories'],
];

const STATUSES = [
    ['', 'All'],
    ['active', 'Active'],
    ['inactive', 'Inactive'],
];

const route = useRoute();
const router = useRouter();
const { currentBusiness, access, can } = inject('shell');

const rows = ref([]);
const categories = ref([]);
const hasMore = ref(false);
const error = ref('');
const isLoading = ref(false);
const isAdding = ref(false);
const search = ref(route.query.q ?? '');

const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const tab = computed(() => (route.query.tab === 'categories' ? 'categories' : 'list'));
const page = computed(() => Number(route.query.page ?? 1));
const canEdit = computed(() => can('products', 'edit'));
const canSeeMoney = computed(() => Boolean(access.value?.money));

function setQuery(changes) {
    router.replace({ query: { ...route.query, page: undefined, ...changes } });
}

async function load() {
    if (!businessId.value || tab.value !== 'list') {
        return;
    }

    isLoading.value = true;
    error.value = '';

    const query = new URLSearchParams();
    const filters = {
        q: route.query.q,
        category_id: route.query.category,
        status: route.query.status,
        stock: route.query.stock,
        page: route.query.page,
    };
    for (const [key, value] of Object.entries(filters)) {
        if (value) {
            query.set(key, value);
        }
    }

    try {
        const json = await authApi(`/v1/client/businesses/${businessId.value}/products?${query}`);
        rows.value = json.data;
        hasMore.value = json.meta?.has_more ?? false;
        categories.value = json.meta?.categories ?? [];
    } catch (failure) {
        error.value = failure.message;
    } finally {
        isLoading.value = false;
    }
}

// Typing waits a moment before the list reloads; a scanner's Enter searches at once.
let searchTimer = null;
function onSearch(isNow = false) {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => setQuery({ q: search.value.trim() || undefined }), isNow ? 0 : 350);
}

function openProduct(productId) {
    router.push({ path: '/product', query: { business: businessId.value, id: productId } });
}

function onSaved(product) {
    isAdding.value = false;
    openProduct(product.product_id);
}

function marginClass(row) {
    return row.margin_percent !== null && row.margin_percent < 0 ? 'down' : '';
}

watch(
    () => [businessId.value, tab.value, route.query.q, route.query.category, route.query.status, route.query.stock, route.query.page],
    load,
    { immediate: true },
);
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Products</h1>
            <div class="sub">{{ currentBusiness?.name ?? '…' }} · catalogue, prices and stock on hand</div>
        </div>
        <div v-if="canEdit && tab === 'list'" class="actions">
            <button type="button" class="btn primary" @click="isAdding = true"><AppIcon name="plus" />Add product</button>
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
            @click="router.replace({ query: { business: route.query.business, tab: key === 'list' ? undefined : key } })"
        >
            {{ label }}
        </button>
    </div>

    <CategoryList v-if="tab === 'categories' && businessId" :business-id="businessId" :can-edit="canEdit" />

    <template v-else>
        <AppAlert :message="error" />

        <div class="card flush">
            <div class="toolbar">
                <div class="grow">
                    <input
                        v-model="search"
                        type="search"
                        placeholder="Name, SKU or scan a barcode…"
                        aria-label="Search products"
                        @input="onSearch()"
                        @keydown.enter.prevent="onSearch(true)"
                    >
                </div>
                <select :value="route.query.category ?? ''" aria-label="Category" style="width: auto" @change="setQuery({ category: $event.target.value || undefined })">
                    <option value="">All categories</option>
                    <option v-for="category in categories" :key="category.category_id" :value="category.category_id">{{ category.name }}</option>
                </select>
                <select :value="route.query.stock ?? ''" aria-label="Stock" style="width: auto" @change="setQuery({ stock: $event.target.value || undefined })">
                    <option value="">Any stock</option>
                    <option value="low">Low stock</option>
                    <option value="out">Out of stock</option>
                </select>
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
                            <th>Product</th>
                            <th>Category</th>
                            <th class="num">Stock</th>
                            <th v-if="canSeeMoney" class="num">Cost</th>
                            <th class="num">Price</th>
                            <th v-if="canSeeMoney" class="num">Margin</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in rows" :key="row.product_id" style="cursor: pointer" @click="openProduct(row.product_id)">
                            <td>
                                <div class="t-main">{{ row.name }}</div>
                                <div class="t-sub">{{ [row.sku, row.barcode].filter(Boolean).join(' · ') || '—' }}</div>
                            </td>
                            <td>{{ row.category_name ?? '—' }}</td>
                            <td class="num">{{ formatQuantity(row.total_stock_quantity) }} {{ row.unit }}</td>
                            <td v-if="canSeeMoney" class="num">{{ formatMoney(row.cost_price) }}</td>
                            <td class="num">{{ formatMoney(row.sale_price) }}</td>
                            <td v-if="canSeeMoney" :class="['num', marginClass(row)]">{{ row.margin_percent === null ? '—' : `${row.margin_percent}%` }}</td>
                            <td>
                                <span :class="['badge', row.is_active ? 'ok' : '']">{{ row.is_active ? 'Active' : 'Inactive' }}</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <p v-if="!isLoading && rows.length === 0 && !error" class="muted" style="padding: 16px">
                {{ route.query.q || route.query.category || route.query.stock || route.query.status ? 'No product matches these filters.' : 'No products yet.' }}
            </p>

            <div v-if="page > 1 || hasMore" class="row" style="justify-content: center; padding: 12px">
                <button type="button" class="btn sm" :disabled="page <= 1 || isLoading" @click="setQuery({ page: page - 1 > 1 ? page - 1 : undefined })">Previous</button>
                <span class="t-sub">Page {{ page }}</span>
                <button type="button" class="btn sm" :disabled="!hasMore || isLoading" @click="setQuery({ page: page + 1 })">Next</button>
            </div>
        </div>
    </template>

    <ProductForm
        v-if="isAdding && businessId"
        :business-id="businessId"
        :categories="categories"
        @saved="onSaved"
        @close="isAdding = false"
    />
</template>
