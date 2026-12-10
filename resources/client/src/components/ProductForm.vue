<script setup>
import { onMounted, reactive } from 'vue';
import { useRequest } from '../request.js';
import AppAlert from './AppAlert.vue';

// Add or edit one product; the parent passes the categories it already loaded.
const props = defineProps({
    businessId: { type: Number, required: true },
    product: { type: Object, default: null },
    categories: { type: Array, default: () => [] },
});

const emit = defineEmits(['saved', 'close']);

const TAX_RATES = [0, 0.25, 3, 5, 12, 18, 28, 40];
const UNITS = ['pcs', 'strip', 'box', 'kg', 'g', 'ltr', 'ml', 'mtr', 'pair', 'set'];

const { error, fieldErrors, isBusy, send } = useRequest();

const form = reactive({
    name: '',
    category_id: null,
    sku: '',
    barcode: '',
    hsn_code: '',
    unit: 'pcs',
    sale_price: '',
    mrp: '',
    tax_rate: 18,
    track_batch: false,
    is_active: true,
    low_stock_quantity: '',
});

const isNew = !props.product;

function hintOf(field) {
    return fieldErrors.value[field]?.[0] ?? '';
}

async function save() {
    const body = { ...form, mrp: form.mrp === '' ? null : form.mrp };
    if (!isNew) {
        delete body.low_stock_quantity;
    }

    const path = `/v1/client/businesses/${props.businessId}/products`;
    const json = isNew
        ? await send(path, { method: 'POST', body })
        : await send(`${path}/${props.product.product_id}`, { method: 'PUT', body });

    if (json) {
        emit('saved', json.data, json.message);
    }
}

onMounted(() => {
    if (!isNew) {
        for (const key of Object.keys(form)) {
            if (key in props.product) {
                form[key] = props.product[key] ?? '';
            }
        }
        form.category_id = props.product.category_id;
        form.tax_rate = Number(props.product.tax_rate);
    }
});
</script>

<template>
    <div class="modal-back" @click.self="emit('close')">
        <form
            class="modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="product-title"
            style="width: min(720px, 100%)"
            novalidate
            @submit.prevent="save"
        >
            <div class="row between">
                <h2 id="product-title">{{ isNew ? 'Add product' : 'Edit product' }}</h2>
                <button type="button" class="btn sm ghost" aria-label="Close" @click="emit('close')">✕</button>
            </div>

            <AppAlert :message="error" />

            <div class="form-grid mt">
                <div :class="['field', 'full', { err: hintOf('name') }]">
                    <label for="product-name">Name</label>
                    <input id="product-name" v-model="form.name" maxlength="150" required>
                    <div v-if="hintOf('name')" class="hint">{{ hintOf('name') }}</div>
                </div>

                <div :class="['field', { err: hintOf('category_id') }]">
                    <label for="product-category">Category</label>
                    <select id="product-category" v-model="form.category_id">
                        <option :value="null">No category</option>
                        <option v-for="category in categories" :key="category.category_id" :value="category.category_id">
                            {{ category.name }}
                        </option>
                    </select>
                    <div v-if="hintOf('category_id')" class="hint">{{ hintOf('category_id') }}</div>
                </div>

                <div :class="['field', { err: hintOf('unit') }]">
                    <label for="product-unit">Unit</label>
                    <input id="product-unit" v-model="form.unit" maxlength="10" list="product-units" required>
                    <datalist id="product-units">
                        <option v-for="unit in UNITS" :key="unit" :value="unit" />
                    </datalist>
                    <div v-if="hintOf('unit')" class="hint">{{ hintOf('unit') }}</div>
                </div>

                <div :class="['field', { err: hintOf('sku') }]">
                    <label for="product-sku">SKU <span class="faint">(optional)</span></label>
                    <input id="product-sku" v-model="form.sku" maxlength="50">
                    <div v-if="hintOf('sku')" class="hint">{{ hintOf('sku') }}</div>
                </div>

                <div :class="['field', { err: hintOf('barcode') }]">
                    <label for="product-barcode">Barcode <span class="faint">(scan or leave empty)</span></label>
                    <input id="product-barcode" v-model="form.barcode" maxlength="50" inputmode="numeric">
                    <div v-if="hintOf('barcode')" class="hint">{{ hintOf('barcode') }}</div>
                </div>

                <div :class="['field', { err: hintOf('sale_price') }]">
                    <label for="product-price">Selling price (incl. GST)</label>
                    <input id="product-price" v-model="form.sale_price" type="number" min="0" step="0.01" required>
                    <div v-if="hintOf('sale_price')" class="hint">{{ hintOf('sale_price') }}</div>
                </div>

                <div :class="['field', { err: hintOf('mrp') }]">
                    <label for="product-mrp">MRP <span class="faint">(optional)</span></label>
                    <input id="product-mrp" v-model="form.mrp" type="number" min="0" step="0.01">
                    <div v-if="hintOf('mrp')" class="hint">{{ hintOf('mrp') }}</div>
                </div>

                <div :class="['field', { err: hintOf('tax_rate') }]">
                    <label for="product-tax">GST rate</label>
                    <select id="product-tax" v-model="form.tax_rate">
                        <option v-for="rate in TAX_RATES" :key="rate" :value="rate">{{ rate }}%</option>
                    </select>
                    <div v-if="hintOf('tax_rate')" class="hint">{{ hintOf('tax_rate') }}</div>
                </div>

                <div :class="['field', { err: hintOf('hsn_code') }]">
                    <label for="product-hsn">HSN code <span class="faint">(optional)</span></label>
                    <input id="product-hsn" v-model="form.hsn_code" maxlength="8" inputmode="numeric">
                    <div v-if="hintOf('hsn_code')" class="hint">{{ hintOf('hsn_code') }}</div>
                </div>

                <div v-if="isNew" :class="['field', { err: hintOf('low_stock_quantity') }]">
                    <label for="product-low">Warn when stock falls to <span class="faint">(optional)</span></label>
                    <input id="product-low" v-model="form.low_stock_quantity" type="number" min="0" step="0.001">
                    <div v-if="hintOf('low_stock_quantity')" class="hint">{{ hintOf('low_stock_quantity') }}</div>
                </div>

                <div :class="['field', 'full', { err: hintOf('track_batch') }]">
                    <label class="check">
                        <input v-model="form.track_batch" type="checkbox"> Track batch number and expiry (medicines, food)
                    </label>
                    <label class="check">
                        <input v-model="form.is_active" type="checkbox"> Active: shown at billing
                    </label>
                    <div v-if="hintOf('track_batch')" class="hint">{{ hintOf('track_batch') }}</div>
                </div>
            </div>

            <div class="row mt" style="justify-content: flex-end">
                <button type="button" class="btn" :disabled="isBusy" @click="emit('close')">Cancel</button>
                <button type="submit" class="btn primary" :disabled="isBusy">{{ isBusy ? 'Saving…' : 'Save product' }}</button>
            </div>
        </form>
    </div>
</template>
