<script setup>
import { computed, inject, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import ConfirmModal from '../components/ConfirmModal.vue';
import HistoryList from '../components/HistoryList.vue';
import PaymentModal from '../components/PaymentModal.vue';
import { formatMoney, formatQuantity, today, useRequest } from '../request.js';

// One purchase: a draft is edited here (lines by search or scan), then received; a received one is read-only.
const route = useRoute();
const router = useRouter();
const { currentBusiness, isOwner, access, can } = inject('shell');
const { error, notice, fieldErrors, isBusy, send } = useRequest();

const purchase = ref(null);
const options = ref({ warehouses: [], tax_rates: [] });
const vendorSearch = ref('');
const vendorMatches = ref([]);
const productSearch = ref('');
const productMatches = ref([]);
const confirming = ref(null);
const isPaying = ref(false);

const form = reactive({
    supplier_party_id: null,
    vendor_name: '',
    warehouse_id: null,
    supplier_invoice_no: '',
    purchase_date: today(),
    other_charges_amount: 0,
    discount_amount: 0,
    remarks: '',
    items: [],
});

const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const purchaseId = computed(() => Number(route.query.id) || null);
const basePath = computed(() => `/v1/client/businesses/${businessId.value}/purchases`);
const canSeeMoney = computed(() => Boolean(access.value?.money));
const isDraft = computed(() => !purchase.value || purchase.value.status === 'draft');
const canEdit = computed(() => isDraft.value && can('purchases', 'edit'));
const canSeeHistory = computed(() => purchaseId.value && (isOwner.value || access.value?.role === 'partner'));
const tab = computed(() => (route.query.tab === 'history' && canSeeHistory.value ? 'history' : 'details'));

// Preview only: the server recomputes every total on save and the landed cost on receive.
const totals = computed(() => {
    const subtotal = form.items.reduce((sum, item) => sum + Number(item.quantity || 0) * Number(item.unit_price || 0), 0);
    const tax = form.items.reduce((sum, item) => sum + Number(item.quantity || 0) * Number(item.unit_price || 0) * Number(item.tax_rate || 0) / 100, 0);

    return { subtotal, tax, grand: subtotal - Number(form.discount_amount || 0) + Number(form.other_charges_amount || 0) + tax };
});

function hintOf(field) {
    return fieldErrors.value[field]?.[0] ?? '';
}

function fillForm(data) {
    purchase.value = data;
    Object.assign(form, {
        supplier_party_id: data.supplier_party_id,
        vendor_name: data.vendor_name,
        warehouse_id: data.warehouse_id,
        supplier_invoice_no: data.supplier_invoice_no ?? '',
        purchase_date: data.purchase_date,
        other_charges_amount: data.other_charges_amount ?? 0,
        discount_amount: data.discount_amount ?? 0,
        remarks: data.remarks ?? '',
        items: data.items.map((item) => ({
            product_id: item.product_id,
            product_name: item.product_name,
            unit: item.unit,
            track_batch: item.track_batch,
            quantity: Number(item.quantity),
            unit_price: item.unit_price ?? '',
            tax_rate: Number(item.tax_rate),
            batch_number: item.batch_number ?? '',
            expiry_date: item.expiry_date ?? '',
            landed_cost: item.landed_cost,
        })),
    });
}

async function load() {
    if (!businessId.value) {
        return;
    }

    const optionsJson = await send(`${basePath.value}/options`);
    options.value = optionsJson?.data ?? options.value;

    if (!purchaseId.value) {
        purchase.value = null;
        form.warehouse_id = options.value.warehouses[0]?.warehouse_id ?? null;

        return;
    }

    const json = await send(`${basePath.value}/${purchaseId.value}`);
    if (json) {
        fillForm(json.data);
    }
}

async function findVendors() {
    const query = vendorSearch.value.trim();
    const json = query ? await authApi(`/v1/client/businesses/${businessId.value}/vendors?q=${encodeURIComponent(query)}`).catch(() => null) : null;
    vendorMatches.value = json?.data.slice(0, 8) ?? [];
}

function pickVendor(vendor) {
    form.supplier_party_id = vendor.party_id;
    form.vendor_name = vendor.name;
    vendorSearch.value = '';
    vendorMatches.value = [];
}

async function findProducts() {
    const query = productSearch.value.trim();
    const json = query ? await authApi(`/v1/client/businesses/${businessId.value}/products?q=${encodeURIComponent(query)}&status=active`).catch(() => null) : null;
    productMatches.value = json?.data.slice(0, 8) ?? [];

    // A scanner sends the exact code: one match is added at once.
    if (productMatches.value.length === 1 && [productMatches.value[0].barcode, productMatches.value[0].sku].includes(query)) {
        addLine(productMatches.value[0]);
    }
}

/** A product already on the bill gets +1, unless it tracks batches (each batch is its own line). */
function addLine(product) {
    const existing = form.items.find((item) => item.product_id === product.product_id && !item.track_batch);
    if (existing) {
        existing.quantity += 1;
    } else {
        form.items.push({
            product_id: product.product_id,
            product_name: product.name,
            unit: product.unit,
            track_batch: product.track_batch,
            quantity: 1,
            unit_price: canSeeMoney.value ? (product.cost_price ?? '') : '',
            tax_rate: Number(product.tax_rate),
            batch_number: '',
            expiry_date: '',
        });
    }
    productSearch.value = '';
    productMatches.value = [];
}

function bodyOf() {
    return {
        supplier_party_id: form.supplier_party_id,
        warehouse_id: form.warehouse_id,
        supplier_invoice_no: form.supplier_invoice_no || null,
        purchase_date: form.purchase_date,
        remarks: form.remarks || null,
        other_charges_amount: form.other_charges_amount || 0,
        discount_amount: form.discount_amount || 0,
        items: form.items.map((item) => ({
            product_id: item.product_id,
            quantity: item.quantity,
            unit_price: item.unit_price === '' ? null : item.unit_price,
            tax_rate: item.tax_rate,
            batch_number: item.batch_number || null,
            expiry_date: item.expiry_date || null,
        })),
    };
}

/** Saves the draft; a new one moves to its own URL so a refresh keeps it. */
async function saveDraft() {
    const json = purchaseId.value
        ? await send(`${basePath.value}/${purchaseId.value}`, { method: 'PUT', body: bodyOf() })
        : await send(basePath.value, { method: 'POST', body: bodyOf() });

    if (json) {
        fillForm(json.data);
        if (!purchaseId.value) {
            router.replace({ query: { ...route.query, id: json.data.purchase_id } });
        }
    }

    return json;
}

async function receive() {
    confirming.value = null;
    if (!(await saveDraft())) {
        return;
    }

    const json = await send(`${basePath.value}/${purchase.value.purchase_id}/receive`, { method: 'POST' });
    if (json) {
        fillForm(json.data);
    }
}

async function cancelDraft() {
    confirming.value = null;
    const json = await send(`${basePath.value}/${purchaseId.value}/cancel`, { method: 'POST' });
    if (json) {
        fillForm(json.data);
    }
}

function runConfirmed() {
    return confirming.value === 'receive' ? receive() : cancelDraft();
}

watch(() => [businessId.value, purchaseId.value], load, { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <div class="crumbs">
                <RouterLink :to="{ path: '/purchases', query: { business: businessId } }">Purchases</RouterLink>
            </div>
            <h1>{{ purchase?.purchase_no ?? (purchaseId ? 'Draft purchase' : 'New purchase') }}</h1>
            <div v-if="purchase" class="sub">{{ purchase.vendor_name }} · {{ purchase.purchase_date }} · {{ purchase.status }}</div>
        </div>
        <div v-if="purchase?.status === 'received' && canSeeMoney && can('payments', 'edit') && purchase.payment_status !== 'paid'" class="actions">
            <button type="button" class="btn primary" @click="isPaying = true">Pay vendor</button>
        </div>
        <div v-if="canEdit" class="actions">
            <button v-if="purchaseId" type="button" class="btn danger" :disabled="isBusy" @click="confirming = 'cancel'">Cancel draft</button>
            <button type="button" class="btn" :disabled="isBusy" @click="saveDraft">Save draft</button>
            <button v-if="canSeeMoney" type="button" class="btn primary" :disabled="isBusy || !form.items.length" @click="confirming = 'receive'">
                <AppIcon name="check" />Receive into stock
            </button>
        </div>
    </div>

    <div v-if="purchaseId" class="tabs" role="tablist">
        <button type="button" role="tab" :aria-selected="tab === 'details'" :class="{ active: tab === 'details' }" @click="router.replace({ query: { ...route.query, tab: undefined } })">Details</button>
        <button v-if="canSeeHistory" type="button" role="tab" :aria-selected="tab === 'history'" :class="{ active: tab === 'history' }" @click="router.replace({ query: { ...route.query, tab: 'history' } })">History</button>
    </div>

    <AppAlert :message="error" />
    <div v-if="notice" class="alert ok"><AppIcon name="check" /><div class="grow">{{ notice }}</div></div>
    <div v-if="canEdit && !canSeeMoney" class="alert">
        <AppIcon name="lock" />
        <div class="grow">Enter what arrived. Someone who can see money (owner, partner, Accounts) fills the rates and receives it into stock.</div>
    </div>

    <HistoryList v-if="tab === 'history'" :path="`${basePath}/${purchaseId}/history`" />

    <template v-else>
        <div class="card">
            <fieldset class="bare" :disabled="!canEdit">
                <div class="form-grid">
                    <div :class="['field', { err: hintOf('supplier_party_id') }]">
                        <label for="purchase-vendor">Vendor</label>
                        <div v-if="form.supplier_party_id" class="row">
                            <b class="grow">{{ form.vendor_name }}</b>
                            <button v-if="canEdit" type="button" class="btn sm ghost" @click="form.supplier_party_id = null">Change</button>
                        </div>
                        <template v-else>
                            <input id="purchase-vendor" v-model="vendorSearch" type="search" placeholder="Search vendors…" @input="findVendors">
                            <div class="list">
                                <button v-for="vendor in vendorMatches" :key="vendor.party_id" type="button" class="list-item" style="width: 100%; text-align: left" @click="pickVendor(vendor)">
                                    {{ vendor.name }} <span class="t-sub">{{ vendor.phone ?? '' }}</span>
                                </button>
                            </div>
                        </template>
                        <div v-if="hintOf('supplier_party_id')" class="hint">{{ hintOf('supplier_party_id') }}</div>
                    </div>

                    <div :class="['field', { err: hintOf('warehouse_id') }]">
                        <label for="purchase-warehouse">Receive into</label>
                        <select id="purchase-warehouse" v-model="form.warehouse_id">
                            <option v-for="warehouse in options.warehouses" :key="warehouse.warehouse_id" :value="warehouse.warehouse_id">{{ warehouse.name }}</option>
                        </select>
                    </div>

                    <div class="field">
                        <label for="purchase-bill">Vendor bill no. <span class="faint">(optional)</span></label>
                        <input id="purchase-bill" v-model="form.supplier_invoice_no" maxlength="50">
                    </div>

                    <div :class="['field', { err: hintOf('purchase_date') }]">
                        <label for="purchase-date">Date</label>
                        <input id="purchase-date" v-model="form.purchase_date" type="date" :max="today()" :disabled="!can('purchases', 'approve')">
                        <div class="hint">{{ hintOf('purchase_date') || (can('purchases', 'approve') ? '' : 'Another date needs Approve on Purchases.') }}</div>
                    </div>
                </div>
            </fieldset>
        </div>

        <div class="card flush mt">
            <div v-if="canEdit" class="toolbar">
                <div class="grow">
                    <input v-model="productSearch" type="search" placeholder="Add product: name, SKU or scan a barcode…" aria-label="Add product" @input="findProducts" @keydown.enter.prevent="findProducts">
                    <div class="list">
                        <button v-for="product in productMatches" :key="product.product_id" type="button" class="list-item" style="width: 100%; text-align: left" @click="addLine(product)">
                            {{ product.name }} <span class="t-sub">{{ product.sku ?? '' }}</span>
                        </button>
                    </div>
                </div>
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th>Batch / expiry</th>
                            <th class="num">Quantity</th>
                            <th v-if="canSeeMoney" class="num">Rate (before GST)</th>
                            <th v-if="canSeeMoney" class="num">GST</th>
                            <th v-if="canSeeMoney" class="num">Amount</th>
                            <th v-if="canSeeMoney && !isDraft" class="num">Landed cost</th>
                            <th v-if="canEdit" />
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(item, index) in form.items" :key="index">
                            <td>
                                <div class="t-main">{{ item.product_name }}</div>
                                <div v-if="hintOf(`items.${index}.product_id`)" class="t-sub down">{{ hintOf(`items.${index}.product_id`) }}</div>
                            </td>
                            <td>
                                <template v-if="item.track_batch">
                                    <input v-model="item.batch_number" :disabled="!canEdit" placeholder="Batch no." maxlength="50" style="width: 110px" :aria-label="`Batch of ${item.product_name}`">
                                    <input v-model="item.expiry_date" :disabled="!canEdit" type="date" style="width: 150px" :aria-label="`Expiry of ${item.product_name}`">
                                    <div v-if="hintOf(`items.${index}.batch_number`)" class="t-sub down">{{ hintOf(`items.${index}.batch_number`) }}</div>
                                </template>
                                <span v-else class="faint">—</span>
                            </td>
                            <td class="num">
                                <input v-model.number="item.quantity" :disabled="!canEdit" type="number" min="0" step="0.001" style="width: 90px" :aria-label="`Quantity of ${item.product_name}`">
                                {{ item.unit }}
                            </td>
                            <td v-if="canSeeMoney" class="num">
                                <input v-model="item.unit_price" :disabled="!canEdit" type="number" min="0" step="0.01" style="width: 100px" :aria-label="`Rate of ${item.product_name}`">
                            </td>
                            <td v-if="canSeeMoney" class="num">
                                <select v-model.number="item.tax_rate" :disabled="!canEdit" style="width: auto" :aria-label="`GST of ${item.product_name}`">
                                    <option v-for="rate in options.tax_rates" :key="rate" :value="rate">{{ rate }}%</option>
                                </select>
                            </td>
                            <td v-if="canSeeMoney" class="num">{{ formatMoney(Number(item.quantity || 0) * Number(item.unit_price || 0)) }}</td>
                            <td v-if="canSeeMoney && !isDraft" class="num">{{ formatMoney(item.landed_cost) }}</td>
                            <td v-if="canEdit" class="num">
                                <button type="button" class="btn sm ghost" :aria-label="`Remove ${item.product_name}`" @click="form.items.splice(index, 1)">✕</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-if="form.items.length === 0" class="muted" style="padding: 16px">{{ hintOf('items') || 'No products yet: search or scan above.' }}</p>
        </div>

        <div class="grid g-side mt">
            <div class="card">
                <div class="field">
                    <label for="purchase-remarks">Remarks <span class="faint">(optional)</span></label>
                    <input id="purchase-remarks" v-model="form.remarks" :disabled="!canEdit" maxlength="255">
                </div>
            </div>

            <div v-if="canSeeMoney" class="card">
                <dl class="dl">
                    <dt>Subtotal</dt>
                    <dd class="num">{{ formatMoney(isDraft ? totals.subtotal : purchase.subtotal) }}</dd>
                    <dt>Freight / other charges</dt>
                    <dd class="num"><input v-model="form.other_charges_amount" :disabled="!canEdit" type="number" min="0" step="0.01" style="width: 110px" aria-label="Other charges"></dd>
                    <dt>Discount</dt>
                    <dd class="num"><input v-model="form.discount_amount" :disabled="!canEdit" type="number" min="0" step="0.01" style="width: 110px" aria-label="Discount"></dd>
                    <dt>GST</dt>
                    <dd class="num">{{ formatMoney(isDraft ? totals.tax : purchase.tax_total) }}</dd>
                    <dt><b>Total</b></dt>
                    <dd class="num"><b>{{ formatMoney(isDraft ? totals.grand : purchase.grand_total) }}</b></dd>
                    <template v-if="!isDraft">
                        <dt>Paid</dt>
                        <dd class="num">{{ formatMoney(purchase.paid_amount) }} <span class="badge">{{ purchase.payment_status }}</span></dd>
                    </template>
                </dl>
                <p class="t-sub mt">Charges less discount are spread over the lines by value into each product's landed cost.</p>
            </div>
        </div>
    </template>

    <PaymentModal
        v-if="isPaying"
        :business-id="businessId"
        :purchase="purchase"
        :can-backdate="can('payments', 'approve')"
        @saved="(message) => { isPaying = false; notice = message; load(); }"
        @close="isPaying = false"
    />

    <ConfirmModal
        v-if="confirming"
        :title="confirming === 'receive' ? 'Receive into stock?' : 'Cancel this draft?'"
        :text="confirming === 'receive' ? 'The purchase gets its number, stock comes in at landed cost, and the total is added to what you owe the vendor. It cannot be edited after this.' : 'The draft stays in the list as cancelled.'"
        :action="confirming === 'receive' ? 'Receive' : 'Cancel draft'"
        :is-busy="isBusy"
        @confirm="runConfirmed"
        @cancel="confirming = null"
    />
</template>
