<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { authApi } from '../api.js';
import { formatQuantity, useRequest } from '../request.js';
import AppAlert from './AppAlert.vue';

// Opening stock or an adjustment for one product; without a preset product the person searches for it first.
const props = defineProps({
    businessId: { type: Number, required: true },
    mode: { type: String, required: true },
    warehouses: { type: Array, required: true },
    productId: { type: Number, default: null },
    canSeeMoney: { type: Boolean, default: false },
});

const emit = defineEmits(['saved', 'close']);

const REASONS = [
    ['damage', 'Damaged'],
    ['expiry', 'Expired'],
    ['count', 'Stock count'],
    ['other', 'Other'],
];

const { error, fieldErrors, isBusy, send } = useRequest();

const search = ref('');
const matches = ref([]);
const product = ref(null);

const form = reactive({
    warehouse_id: props.warehouses[0]?.warehouse_id ?? null,
    quantity: '',
    unit_cost: '',
    batch_number: '',
    expiry_date: '',
    mrp: '',
    product_batch_id: null,
    reason: 'damage',
    remarks: '',
});

const isOpening = computed(() => props.mode === 'opening');
const basePath = computed(() => `/v1/client/businesses/${props.businessId}`);

// An adjustment names one of the batches held in the chosen warehouse.
const warehouseBatches = computed(() => (product.value?.batches ?? []).filter((batch) => batch.warehouse_id === form.warehouse_id));

function hintOf(field) {
    return fieldErrors.value[field]?.[0] ?? '';
}

async function findProducts() {
    const query = search.value.trim();
    if (!query) {
        matches.value = [];

        return;
    }

    const json = await authApi(`${basePath.value}/products?q=${encodeURIComponent(query)}`).catch(() => null);
    matches.value = json?.data.slice(0, 8) ?? [];
}

async function pickProduct(productId) {
    const json = await send(`${basePath.value}/products/${productId}`);
    product.value = json?.data ?? null;
    matches.value = [];
}

async function save() {
    const common = { product_id: product.value.product_id, warehouse_id: form.warehouse_id, quantity: form.quantity, remarks: form.remarks || null };
    const body = isOpening.value
        ? {
            ...common,
            unit_cost: props.canSeeMoney ? form.unit_cost || 0 : null,
            batch_number: form.batch_number || null,
            expiry_date: form.expiry_date || null,
            mrp: form.mrp || null,
        }
        : { ...common, reason: form.reason, product_batch_id: form.product_batch_id };

    const json = await send(`${basePath.value}/stock/${isOpening.value ? 'opening' : 'adjustments'}`, { method: 'POST', body });
    if (json) {
        emit('saved', json.message);
    }
}

onMounted(() => {
    if (props.productId) {
        pickProduct(props.productId);
    }
});
</script>

<template>
    <div class="modal-back" @click.self="emit('close')">
        <form
            class="modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="stock-move-title"
            style="width: min(560px, 100%)"
            novalidate
            @submit.prevent="save"
        >
            <div class="row between">
                <h2 id="stock-move-title">{{ isOpening ? 'Add opening stock' : 'Adjust stock' }}</h2>
                <button type="button" class="btn sm ghost" aria-label="Close" @click="emit('close')">✕</button>
            </div>

            <AppAlert :message="error" />

            <div v-if="!product" class="field mt">
                <label for="stock-search">Product</label>
                <input
                    id="stock-search"
                    v-model="search"
                    type="search"
                    placeholder="Name, SKU or scan a barcode…"
                    autofocus
                    @input="findProducts"
                    @keydown.enter.prevent="findProducts"
                >
                <div class="list">
                    <button
                        v-for="match in matches"
                        :key="match.product_id"
                        type="button"
                        class="list-item"
                        style="width: 100%; text-align: left"
                        @click="pickProduct(match.product_id)"
                    >
                        <span class="t-main grow">{{ match.name }}</span>
                        <span class="t-sub">{{ formatQuantity(match.total_stock_quantity) }} {{ match.unit }}</span>
                    </button>
                </div>
            </div>

            <template v-else>
                <p class="mt">
                    <b>{{ product.name }}</b>
                    <span class="t-sub"> · {{ formatQuantity(product.total_stock_quantity) }} {{ product.unit }} in stock</span>
                    <button v-if="!productId" type="button" class="btn sm ghost" @click="product = null">Change</button>
                </p>

                <div class="form-grid mt">
                    <div :class="['field', { err: hintOf('warehouse_id') }]">
                        <label for="stock-warehouse">Warehouse</label>
                        <select id="stock-warehouse" v-model="form.warehouse_id">
                            <option v-for="warehouse in warehouses" :key="warehouse.warehouse_id" :value="warehouse.warehouse_id">
                                {{ warehouse.name }}
                            </option>
                        </select>
                        <div v-if="hintOf('warehouse_id')" class="hint">{{ hintOf('warehouse_id') }}</div>
                    </div>

                    <div :class="['field', { err: hintOf('quantity') }]">
                        <label for="stock-quantity">{{ isOpening ? `Quantity (${product.unit})` : `Change (+ add, − remove)` }}</label>
                        <input id="stock-quantity" v-model="form.quantity" type="number" step="0.001" required>
                        <div v-if="hintOf('quantity')" class="hint">{{ hintOf('quantity') }}</div>
                    </div>

                    <template v-if="isOpening">
                        <div v-if="canSeeMoney" :class="['field', { err: hintOf('unit_cost') }]">
                            <label for="stock-cost">Cost of one {{ product.unit }}</label>
                            <input id="stock-cost" v-model="form.unit_cost" type="number" min="0" step="0.01">
                            <div v-if="hintOf('unit_cost')" class="hint">{{ hintOf('unit_cost') }}</div>
                        </div>

                        <template v-if="product.track_batch">
                            <div :class="['field', { err: hintOf('batch_number') }]">
                                <label for="stock-batch">Batch number</label>
                                <input id="stock-batch" v-model="form.batch_number" maxlength="50">
                                <div v-if="hintOf('batch_number')" class="hint">{{ hintOf('batch_number') }}</div>
                            </div>
                            <div :class="['field', { err: hintOf('expiry_date') }]">
                                <label for="stock-expiry">Expiry date</label>
                                <input id="stock-expiry" v-model="form.expiry_date" type="date">
                                <div v-if="hintOf('expiry_date')" class="hint">{{ hintOf('expiry_date') }}</div>
                            </div>
                            <div :class="['field', { err: hintOf('mrp') }]">
                                <label for="stock-mrp">Batch MRP <span class="faint">(optional)</span></label>
                                <input id="stock-mrp" v-model="form.mrp" type="number" min="0" step="0.01">
                            </div>
                        </template>
                    </template>

                    <template v-else>
                        <div :class="['field', { err: hintOf('reason') }]">
                            <label for="stock-reason">Reason</label>
                            <select id="stock-reason" v-model="form.reason">
                                <option v-for="[value, label] in REASONS" :key="value" :value="value">{{ label }}</option>
                            </select>
                        </div>
                        <div v-if="product.track_batch" :class="['field', { err: hintOf('product_batch_id') }]">
                            <label for="stock-batch-pick">Batch</label>
                            <select id="stock-batch-pick" v-model="form.product_batch_id">
                                <option :value="null">Pick a batch</option>
                                <option v-for="batch in warehouseBatches" :key="batch.product_batch_id" :value="batch.product_batch_id">
                                    {{ batch.batch_number }} · {{ formatQuantity(batch.quantity) }} left{{ batch.expiry_date ? ` · exp ${batch.expiry_date}` : '' }}
                                </option>
                            </select>
                            <div v-if="hintOf('product_batch_id')" class="hint">{{ hintOf('product_batch_id') }}</div>
                        </div>
                    </template>

                    <div class="field full">
                        <label for="stock-remarks">Note <span class="faint">(optional)</span></label>
                        <input id="stock-remarks" v-model="form.remarks" maxlength="200">
                    </div>
                </div>

                <div class="row mt" style="justify-content: flex-end">
                    <button type="button" class="btn" :disabled="isBusy" @click="emit('close')">Cancel</button>
                    <button type="submit" class="btn primary" :disabled="isBusy">{{ isBusy ? 'Saving…' : 'Save' }}</button>
                </div>
            </template>
        </form>
    </div>
</template>
