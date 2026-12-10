<script setup>
import { computed, inject, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import { formatMoney, formatQuantity, useRequest } from '../request.js';

// The sale counter: scan or search products, pick a customer (or walk-in), hold the bill (F6) or take the money and confirm (F9).
const route = useRoute();
const router = useRouter();
const { currentBusiness, can } = inject('shell');
const { error, notice, fieldErrors, isBusy, send } = useRequest();

const options = ref({ warehouses: [], payment_methods: {} });
const heldBills = ref([]);
const scanBox = ref(null);
const productSearch = ref('');
const productMatches = ref([]);
const customerSearch = ref('');
const customerMatches = ref([]);
const customer = ref(null);
const creditNotes = ref([]);
const isAddingCustomer = ref(false);
const newCustomer = reactive({ name: '', phone: '' });

// One key per bill: a double click or a retry after a timeout never sells twice.
let idempotencyKey = crypto.randomUUID();

const bill = reactive(emptyBill());

function emptyBill() {
    return {
        warehouse_id: null,
        hold_label: '',
        discount_amount: 0,
        delivery_method: 'pickup',
        delivery_address_id: null,
        shipping_charge: 0,
        remarks: '',
        items: [],
        payments: [],
    };
}

const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const basePath = computed(() => `/v1/client/businesses/${businessId.value}/orders`);
const orderId = computed(() => Number(route.query.id) || null);

// Preview only, GST included as on the shelf; the server works out the GST split and rounding.
const totals = computed(() => {
    const lines = bill.items.reduce((sum, item) => sum + Number(item.quantity || 0) * Number(item.unit_price || 0) - Number(item.discount_amount || 0), 0);
    const mainRate = bill.items.reduce((best, item) => (Number(item.quantity) * Number(item.unit_price) > best.value ? { value: Number(item.quantity) * Number(item.unit_price), rate: Number(item.tax_rate) } : best), { value: -1, rate: 0 }).rate;
    const shipping = bill.delivery_method === 'delivery' ? Number(bill.shipping_charge || 0) * (1 + mainRate / 100) : 0;
    const total = Math.round(lines - Number(bill.discount_amount || 0) + shipping);
    const paid = bill.payments.reduce((sum, payment) => sum + Number(payment.amount || 0), 0);

    return { lines, shipping, total, paid, due: Math.max(total - paid, 0) };
});

function hintOf(field) {
    return fieldErrors.value[field]?.[0] ?? '';
}

async function loadHeld() {
    const json = await authApi(`${basePath.value}?status=draft`).catch(() => null);
    heldBills.value = json?.data ?? [];
}

async function load() {
    if (!businessId.value) {
        return;
    }

    const optionsJson = await authApi(`${basePath.value}/options`).catch(() => null);
    options.value = optionsJson?.data ?? options.value;
    loadHeld();

    Object.assign(bill, emptyBill(), { warehouse_id: options.value.warehouses[0]?.warehouse_id ?? null });
    customer.value = null;

    if (orderId.value) {
        const json = await send(`${basePath.value}/${orderId.value}`);
        if (json?.data.status === 'draft') {
            resume(json.data);
        } else if (json) {
            router.replace({ path: '/order', query: { business: businessId.value, id: orderId.value } });
        }
    }
    focusScan();
}

/** A held bill back on the counter; its prices are shown again as they were held. */
async function resume(order) {
    Object.assign(bill, {
        warehouse_id: order.warehouse_id,
        hold_label: order.hold_label ?? '',
        delivery_method: order.delivery_method,
        delivery_address_id: order.party_info?.delivery_address_id ?? null,
        shipping_charge: Number(order.shipping_charge),
        remarks: order.remarks ?? '',
        discount_amount: 0,
        payments: [],
        items: order.items.map((item) => ({
            product_id: item.product_id,
            product_name: item.product_name,
            unit: item.unit,
            tax_rate: Number(item.tax_rate),
            quantity: Number(item.quantity),
            unit_price: item.price_with_tax,
            discount_amount: item.line_discount_with_tax,
            stock_quantity: item.stock_quantity,
            barcode: item.barcode,
            sku: item.sku,
        })),
    });

    if (order.customer_party_id) {
        const json = await authApi(`/v1/client/businesses/${businessId.value}/customers/${order.customer_party_id}`).catch(() => null);
        customer.value = json?.data ?? { party_id: order.customer_party_id, name: order.customer_name, addresses: [] };
    }
}

function focusScan() {
    nextTick(() => scanBox.value?.focus());
}

async function findProducts() {
    const query = productSearch.value.trim();
    const json = query ? await authApi(`/v1/client/businesses/${businessId.value}/products?q=${encodeURIComponent(query)}&status=active`).catch(() => null) : null;
    productMatches.value = json?.data.slice(0, 8) ?? [];

    // A scanner sends the exact code: one match goes straight onto the bill.
    if (productMatches.value.length === 1 && [productMatches.value[0].barcode, productMatches.value[0].sku].includes(query)) {
        addLine(productMatches.value[0]);
    }
}

/** The same product again adds 1 to its line. */
function addLine(product) {
    const existing = bill.items.find((item) => item.product_id === product.product_id);
    if (existing) {
        existing.quantity += 1;
    } else {
        bill.items.push({
            product_id: product.product_id,
            product_name: product.name,
            unit: product.unit,
            tax_rate: Number(product.tax_rate),
            quantity: 1,
            unit_price: Number(product.sale_price),
            discount_amount: 0,
            stock_quantity: product.total_stock_quantity,
            barcode: product.barcode,
            sku: product.sku,
        });
    }
    productSearch.value = '';
    productMatches.value = [];
    focusScan();
}

async function findCustomers() {
    const query = customerSearch.value.trim();
    const json = query ? await authApi(`/v1/client/businesses/${businessId.value}/customers?q=${encodeURIComponent(query)}`).catch(() => null) : null;
    customerMatches.value = json?.data.slice(0, 8) ?? [];
}

async function pickCustomer(match) {
    const json = await authApi(`/v1/client/businesses/${businessId.value}/customers/${match.party_id}`).catch(() => null);
    customer.value = json?.data ?? match;
    customerSearch.value = '';
    customerMatches.value = [];
}

async function addCustomer() {
    const json = await send(`/v1/client/businesses/${businessId.value}/customers`, {
        method: 'POST',
        body: { name: newCustomer.name, phone: newCustomer.phone || null },
    });
    if (json) {
        customer.value = { ...json.data, addresses: [] };
        isAddingCustomer.value = false;
        Object.assign(newCustomer, { name: '', phone: '' });
    }
}

/** The customer's credit notes with something left, to spend on this bill. */
async function loadCreditNotes() {
    const partyId = customer.value?.party_id;
    const json = partyId ? await authApi(`/v1/client/businesses/${businessId.value}/credit-notes?party_id=${partyId}&status=open`).catch(() => null) : null;
    creditNotes.value = json?.data ?? [];
}

function useCreditNote(note) {
    const used = bill.payments.filter((payment) => payment.credit_note_id === note.credit_note_id).reduce((sum, payment) => sum + Number(payment.amount), 0);
    const amount = Math.min(note.balance - used, totals.value.due);
    if (amount > 0) {
        bill.payments.push({ payment_method: 'credit_note', credit_note_id: note.credit_note_id, amount, transaction_reference: '', label: note.credit_note_no });
    }
}

function clearCustomer() {
    customer.value = null;
    bill.delivery_method = 'pickup';
    bill.delivery_address_id = null;
}

function addPayment() {
    const [firstMethod] = Object.keys(options.value.payment_methods);
    bill.payments.push({ payment_method: firstMethod ?? 'cash', amount: totals.value.due, transaction_reference: '' });
}

function bodyOf(isConfirm) {
    return {
        customer_party_id: customer.value?.party_id ?? null,
        warehouse_id: bill.warehouse_id,
        hold_label: bill.hold_label || null,
        delivery_method: bill.delivery_method,
        delivery_address_id: bill.delivery_method === 'delivery' ? bill.delivery_address_id : null,
        shipping_charge: bill.delivery_method === 'delivery' ? bill.shipping_charge || 0 : 0,
        discount_amount: bill.discount_amount || 0,
        remarks: bill.remarks || null,
        items: bill.items.map((item) => ({
            product_id: item.product_id,
            quantity: item.quantity,
            unit_price: item.unit_price,
            discount_amount: item.discount_amount || 0,
        })),
        confirm: isConfirm,
        payments: isConfirm
            ? bill.payments.filter((payment) => Number(payment.amount) > 0).map(({ label, ...payment }) => ({ ...payment, transaction_reference: payment.transaction_reference || null }))
            : [],
        ...(orderId.value ? {} : { idempotency_key: idempotencyKey }),
    };
}

/** Hold (F6) keeps the bill as a draft and clears the counter; confirm (F9) sells it and opens the order. */
async function save(isConfirm) {
    if (isBusy.value || bill.items.length === 0) {
        return;
    }

    const json = orderId.value
        ? await send(`${basePath.value}/${orderId.value}`, { method: 'PUT', body: bodyOf(isConfirm) })
        : await send(basePath.value, { method: 'POST', body: bodyOf(isConfirm) });

    if (!json) {
        return;
    }

    idempotencyKey = crypto.randomUUID();
    if (isConfirm) {
        router.push({ path: '/order', query: { business: businessId.value, id: json.data.order_id } });

        return;
    }

    const message = `Bill held${json.data.hold_label ? ` · ${json.data.hold_label}` : ''}.`;
    if (orderId.value) {
        await router.replace({ query: { business: businessId.value } });
    } else {
        await load();
    }
    notice.value = message;
}

async function discard() {
    const json = await send(`${basePath.value}/${orderId.value}/cancel`, { method: 'POST' });
    if (json) {
        router.replace({ query: { business: businessId.value } });
    }
}

function onKey(event) {
    const actions = {
        F2: focusScan,
        F4: () => document.getElementById('sale-customer')?.focus(),
        F6: () => save(false),
        F8: addPayment,
        F9: () => save(true),
    };
    const action = event.ctrlKey && event.key === 'Enter' ? actions.F9 : actions[event.key];
    if (action) {
        event.preventDefault();
        action();
    }
}

onMounted(() => window.addEventListener('keydown', onKey));
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
watch(() => [businessId.value, orderId.value], load, { immediate: true });
watch(() => customer.value?.party_id, loadCreditNotes);
</script>

<template>
    <div class="page-head">
        <div>
            <h1>{{ orderId ? 'Held bill' : 'New sale' }}</h1>
            <div class="sub">
                <kbd>F2</kbd> product · <kbd>F4</kbd> customer · <kbd>F6</kbd> hold · <kbd>F8</kbd> payment · <kbd>F9</kbd> confirm
            </div>
        </div>
        <div class="actions">
            <select v-model="bill.warehouse_id" aria-label="Sell from" style="width: auto">
                <option v-for="warehouse in options.warehouses" :key="warehouse.warehouse_id" :value="warehouse.warehouse_id">{{ warehouse.name }}</option>
            </select>
        </div>
    </div>

    <div v-if="heldBills.length" class="row mt" style="flex-wrap: wrap; gap: 6px">
        <span class="t-sub">Held:</span>
        <RouterLink
            v-for="held in heldBills"
            :key="held.order_id"
            :class="['chip', { active: held.order_id === orderId }]"
            :to="{ path: '/sale', query: { business: businessId, id: held.order_id } }"
        >
            {{ held.hold_label || held.customer_name }} · {{ formatMoney(held.grand_total) }}
        </RouterLink>
    </div>

    <AppAlert :message="error" />
    <div v-if="notice" class="alert ok mt"><AppIcon name="check" /><div class="grow">{{ notice }}</div></div>

    <div class="grid g-side mt">
        <div class="card flush">
            <div class="toolbar">
                <div class="grow">
                    <input
                        ref="scanBox"
                        v-model="productSearch"
                        type="search"
                        placeholder="Scan a barcode, or type a name / SKU…"
                        aria-label="Add product"
                        @input="findProducts"
                        @keydown.enter.prevent="findProducts"
                    >
                    <div class="list">
                        <button v-for="product in productMatches" :key="product.product_id" type="button" class="list-item" style="width: 100%; text-align: left" @click="addLine(product)">
                            {{ product.name }}
                            <span class="t-sub">{{ formatMoney(product.sale_price) }} · {{ formatQuantity(product.total_stock_quantity) }} {{ product.unit }} in stock</span>
                        </button>
                    </div>
                </div>
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th class="num">Quantity</th>
                            <th class="num">Price (incl. GST)</th>
                            <th class="num">Discount</th>
                            <th class="num">Amount</th>
                            <th />
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(item, index) in bill.items" :key="item.product_id">
                            <td>
                                <div class="t-main">{{ item.product_name }}</div>
                                <div :class="['t-sub', { down: Number(item.stock_quantity) < item.quantity }]">{{ formatQuantity(item.stock_quantity) }} {{ item.unit }} in stock · GST {{ item.tax_rate }}%</div>
                                <div v-if="hintOf(`items.${index}.product_id`)" class="t-sub down">{{ hintOf(`items.${index}.product_id`) }}</div>
                            </td>
                            <td class="num"><input v-model.number="item.quantity" type="number" min="0.001" step="0.001" style="width: 80px" :aria-label="`Quantity of ${item.product_name}`"></td>
                            <td class="num"><input v-model.number="item.unit_price" type="number" min="0" step="0.01" style="width: 100px" :aria-label="`Price of ${item.product_name}`"></td>
                            <td class="num"><input v-model.number="item.discount_amount" type="number" min="0" step="0.01" style="width: 80px" :aria-label="`Discount on ${item.product_name}`"></td>
                            <td class="num">{{ formatMoney(item.quantity * item.unit_price - (item.discount_amount || 0)) }}</td>
                            <td class="num"><button type="button" class="btn sm ghost" :aria-label="`Remove ${item.product_name}`" @click="bill.items.splice(index, 1)">✕</button></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-if="bill.items.length === 0" class="muted" style="padding: 16px">{{ hintOf('items') || hintOf('quantity') || 'Scan or search to add products.' }}</p>
            <p v-else-if="hintOf('quantity')" class="t-sub down" style="padding: 0 16px 12px">{{ hintOf('quantity') }}</p>
        </div>

        <div>
            <div class="card">
                <div :class="['field', { err: hintOf('customer_party_id') }]">
                    <label for="sale-customer">Customer</label>
                    <div v-if="customer" class="row">
                        <div class="grow">
                            <b>{{ customer.name }}</b>
                            <div class="t-sub">{{ customer.phone ?? '' }}</div>
                        </div>
                        <button type="button" class="btn sm ghost" @click="clearCustomer">Walk-in</button>
                    </div>
                    <template v-else-if="isAddingCustomer">
                        <input v-model="newCustomer.name" placeholder="Name" maxlength="150" aria-label="New customer name">
                        <input v-model="newCustomer.phone" class="mt" placeholder="Mobile (optional)" maxlength="15" aria-label="New customer mobile">
                        <div class="row mt">
                            <button type="button" class="btn sm" @click="isAddingCustomer = false">Cancel</button>
                            <button type="button" class="btn sm primary" :disabled="isBusy || !newCustomer.name" @click="addCustomer">Add customer</button>
                        </div>
                    </template>
                    <template v-else>
                        <input id="sale-customer" v-model="customerSearch" type="search" placeholder="Walk-in · search name or mobile…" @input="findCustomers">
                        <div class="list">
                            <button v-for="match in customerMatches" :key="match.party_id" type="button" class="list-item" style="width: 100%; text-align: left" @click="pickCustomer(match)">
                                {{ match.name }} <span class="t-sub">{{ match.phone ?? '' }}</span>
                            </button>
                        </div>
                        <button v-if="can('customers', 'edit')" type="button" class="btn sm ghost mt" @click="isAddingCustomer = true; newCustomer.name = customerSearch">+ New customer</button>
                    </template>
                </div>

                <div class="field mt">
                    <label>Delivery</label>
                    <div class="seg" role="radiogroup" aria-label="Delivery">
                        <button type="button" role="radio" :aria-checked="bill.delivery_method === 'pickup'" :class="{ active: bill.delivery_method === 'pickup' }" @click="bill.delivery_method = 'pickup'">Pickup</button>
                        <button type="button" role="radio" :aria-checked="bill.delivery_method === 'delivery'" :class="{ active: bill.delivery_method === 'delivery' }" :disabled="!customer" @click="bill.delivery_method = 'delivery'">Delivery</button>
                    </div>
                </div>
                <template v-if="bill.delivery_method === 'delivery'">
                    <div :class="['field', 'mt', { err: hintOf('delivery_address_id') }]">
                        <label for="sale-address">Deliver to</label>
                        <select id="sale-address" v-model="bill.delivery_address_id">
                            <option :value="null" disabled>Pick an address</option>
                            <option v-for="address in customer?.addresses ?? []" :key="address.party_address_id" :value="address.party_address_id">
                                {{ address.label ?? '' }} {{ address.address_line1 }}, {{ address.city }}
                            </option>
                        </select>
                        <div v-if="hintOf('delivery_address_id')" class="hint">{{ hintOf('delivery_address_id') }}</div>
                    </div>
                    <div class="field mt">
                        <label for="sale-shipping">Delivery charge <span class="faint">(before GST)</span></label>
                        <input id="sale-shipping" v-model.number="bill.shipping_charge" type="number" min="0" step="0.01">
                    </div>
                </template>
            </div>

            <div class="card mt">
                <dl class="dl">
                    <dt>Items</dt>
                    <dd class="num">{{ formatMoney(totals.lines) }}</dd>
                    <dt>Bill discount</dt>
                    <dd class="num"><input v-model.number="bill.discount_amount" type="number" min="0" step="0.01" style="width: 100px" aria-label="Bill discount"></dd>
                    <template v-if="totals.shipping">
                        <dt>Delivery (incl. GST)</dt>
                        <dd class="num">{{ formatMoney(totals.shipping) }}</dd>
                    </template>
                    <dt><b>Total</b></dt>
                    <dd class="num"><b>{{ formatMoney(totals.total) }}</b></dd>
                </dl>
                <div v-if="hintOf('discount_amount')" class="t-sub down">{{ hintOf('discount_amount') }}</div>

                <div class="row between mt">
                    <b>Payment</b>
                    <button type="button" class="btn sm" @click="addPayment"><AppIcon name="plus" />Add <kbd>F8</kbd></button>
                </div>
                <div v-if="creditNotes.length" class="row mt" style="flex-wrap: wrap; gap: 6px">
                    <button v-for="note in creditNotes" :key="note.credit_note_id" type="button" class="chip" @click="useCreditNote(note)">
                        Use {{ note.credit_note_no }} · {{ formatMoney(note.balance) }}
                    </button>
                </div>
                <div v-for="(payment, index) in bill.payments" :key="index" class="row mt">
                    <span v-if="payment.payment_method === 'credit_note'" class="grow">Credit note {{ payment.label }}</span>
                    <select v-else v-model="payment.payment_method" style="width: auto" :aria-label="`Method of payment ${index + 1}`">
                        <option v-for="(label, value) in options.payment_methods" :key="value" :value="value">{{ label }}</option>
                    </select>
                    <input v-model.number="payment.amount" type="number" min="0" step="0.01" style="width: 100px" :aria-label="`Amount of payment ${index + 1}`">
                    <input v-if="payment.payment_method !== 'cash'" v-model="payment.transaction_reference" placeholder="UTR / ref" maxlength="100" style="width: 110px" :aria-label="`Reference of payment ${index + 1}`">
                    <button type="button" class="btn sm ghost" aria-label="Remove payment" @click="bill.payments.splice(index, 1)">✕</button>
                </div>
                <p class="t-sub mt">
                    {{ totals.due > 0 ? (customer ? `${formatMoney(totals.due)} goes on ${customer.name}'s account.` : `${formatMoney(totals.due)} still to take: a walk-in pays in full.`) : 'Fully paid.' }}
                </p>
                <div v-if="hintOf('payments')" class="t-sub down">{{ hintOf('payments') }}</div>

                <div class="field mt">
                    <label for="sale-label">Hold label <span class="faint">(optional)</span></label>
                    <input id="sale-label" v-model="bill.hold_label" placeholder="Token 7, Blue shirt…" maxlength="30">
                </div>

                <div class="row mt" style="justify-content: flex-end; flex-wrap: wrap">
                    <button v-if="orderId && can('sales', 'approve')" type="button" class="btn danger" :disabled="isBusy" @click="discard">Discard</button>
                    <button type="button" class="btn" :disabled="isBusy || !bill.items.length" @click="save(false)">Hold <kbd>F6</kbd></button>
                    <button type="button" class="btn primary" :disabled="isBusy || !bill.items.length" @click="save(true)"><AppIcon name="check" />Confirm <kbd>F9</kbd></button>
                </div>
            </div>
        </div>
    </div>
</template>
