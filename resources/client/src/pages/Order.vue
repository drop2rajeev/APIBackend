<script setup>
import { computed, inject, ref, shallowRef, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import CommissionCard from '../components/CommissionCard.vue';
import ConfirmModal from '../components/ConfirmModal.vue';
import HistoryList from '../components/HistoryList.vue';
import ReturnModal from '../components/ReturnModal.vue';
import { authApi } from '../api.js';
import { formatMoney, formatQuantity, useRequest } from '../request.js';

// One confirmed (or cancelled) order: everything "as at order time" comes from its snapshot.
const route = useRoute();
const router = useRouter();
const { currentBusiness, isOwner, access, can } = inject('shell');
const { error, notice, isBusy, send } = useRequest();

/** Razorpay texts / emails the link to the customer; the link is also copied for WhatsApp. */
async function sendPaymentLink() {
    const json = await send(`/v1/client/businesses/${businessId.value}/payment-links`, { method: 'POST', body: { order_id: order.value.order_id } });
    if (json) {
        await navigator.clipboard?.writeText(json.data.short_url).catch(() => null);
        notice.value = `${json.message} ${json.data.short_url} (copied)`;
    }
}

const order = ref(null);
const payments = ref([]);
const isCancelling = ref(false);
const isTakingPayment = ref(false);
const isReturning = ref(false);
// A component is kept raw (shallowRef): Vue never makes it reactive.
const PaymentModal = shallowRef(null);

const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const orderId = computed(() => Number(route.query.id) || null);
const basePath = computed(() => `/v1/client/businesses/${businessId.value}/orders/${orderId.value}`);
const canSeeMoney = computed(() => Boolean(access.value?.money));
const canSeeHistory = computed(() => isOwner.value || access.value?.role === 'partner');
const tab = computed(() => (route.query.tab === 'history' && canSeeHistory.value ? 'history' : 'details'));
const canReturn = computed(() => order.value?.items.some((item) => Number(item.quantity) > Number(item.returned_quantity)));
const due = computed(() => (order.value ? Number(order.value.grand_total) - Number(order.value.paid_amount) : 0));

async function load() {
    if (!businessId.value || !orderId.value) {
        return;
    }

    const json = await send(basePath.value);
    order.value = json?.data ?? null;
    if (order.value?.status === 'draft') {
        router.replace({ path: '/sale', query: { business: businessId.value, id: orderId.value } });

        return;
    }

    if (can('payments', 'view')) {
        const paid = await authApi(`/v1/client/businesses/${businessId.value}/payments?order_id=${orderId.value}`).catch(() => null);
        payments.value = paid?.data ?? [];
    }
}

/** The payment box is only fetched when it is opened. */
async function openPayment() {
    PaymentModal.value ??= (await import('../components/PaymentModal.vue')).default;
    isTakingPayment.value = true;
}

async function cancelOrder() {
    isCancelling.value = false;
    const json = await send(`${basePath.value}/cancel`, { method: 'POST' });
    if (json) {
        order.value = json.data;
    }
}

function onPaid(message) {
    isTakingPayment.value = false;
    load().then(() => {
        notice.value = message;
    });
}

watch(() => [businessId.value, orderId.value], load, { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <div class="crumbs">
                <RouterLink :to="{ path: '/orders', query: { business: businessId } }">Orders</RouterLink>
            </div>
            <h1 class="mono">{{ order?.order_no ?? 'Order' }}</h1>
            <div v-if="order?.invoice" class="sub mono">Invoice {{ order.invoice.invoice_no }} <span v-if="order.invoice.status === 'cancelled'" class="badge">Cancelled</span></div>
            <div v-if="order" class="sub">{{ order.customer_name }} · {{ order.order_date }} · {{ order.status }}</div>
        </div>
        <div v-if="order?.status === 'confirmed'" class="actions">
            <button v-if="can('orders', 'approve') && Number(order.paid_amount) === 0" type="button" class="btn danger" :disabled="isBusy" @click="isCancelling = true">Cancel order</button>
            <button v-if="can('orders', 'edit') && canReturn" type="button" class="btn" @click="isReturning = true">Return items</button>
            <RouterLink class="btn" :to="{ path: '/returns', query: { business: businessId } }">Returns</RouterLink>
            <RouterLink v-if="order.invoice" class="btn" :to="{ path: '/document', query: { business: businessId, type: 'invoice', id: order.invoice.invoice_id } }">Invoice</RouterLink>
            <button v-if="can('payments', 'edit') && due > 0 && order.customer_party_id" type="button" class="btn" :disabled="isBusy" @click="sendPaymentLink">Payment link</button>
            <button v-if="can('payments', 'edit') && due > 0" type="button" class="btn primary" @click="openPayment">Take payment</button>
        </div>
    </div>

    <div class="tabs" role="tablist">
        <button type="button" role="tab" :aria-selected="tab === 'details'" :class="{ active: tab === 'details' }" @click="router.replace({ query: { ...route.query, tab: undefined } })">Details</button>
        <button v-if="canSeeHistory" type="button" role="tab" :aria-selected="tab === 'history'" :class="{ active: tab === 'history' }" @click="router.replace({ query: { ...route.query, tab: 'history' } })">Timeline</button>
    </div>

    <AppAlert :message="error" />
    <div v-if="notice" class="alert ok"><AppIcon name="check" /><div class="grow">{{ notice }}</div></div>

    <HistoryList v-if="tab === 'history'" :path="`${basePath}/history`" />

    <template v-else-if="order">
        <div class="grid g-side">
            <div class="card flush">
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Product</th>
                                <th class="num">Quantity</th>
                                <th class="num">Rate (before GST)</th>
                                <th class="num">Discount</th>
                                <th class="num">GST</th>
                                <th class="num">Amount</th>
                                <th v-if="canSeeMoney" class="num">Cost</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item in order.items" :key="item.order_item_id">
                                <td>
                                    <div class="t-main">{{ item.product_name }}</div>
                                    <div class="t-sub">{{ item.hsn_code ? `HSN ${item.hsn_code}` : '' }}</div>
                                </td>
                                <td class="num">
                                    {{ formatQuantity(item.quantity) }} {{ item.unit }}
                                    <div v-if="Number(item.returned_quantity)" class="t-sub">{{ formatQuantity(item.returned_quantity) }} returned</div>
                                </td>
                                <td class="num">{{ formatMoney(item.unit_price) }}</td>
                                <td class="num">{{ formatMoney(item.discount_amount) }}</td>
                                <td class="num">{{ formatMoney(item.tax_amount) }} <span class="t-sub">{{ Number(item.tax_rate) }}%</span></td>
                                <td class="num">{{ formatMoney(Number(item.line_total) + Number(item.tax_amount)) }}</td>
                                <td v-if="canSeeMoney" class="num">{{ formatMoney(item.unit_cost * item.quantity) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div>
                <div class="card">
                    <h3>Customer <span class="t-sub">as at order time</span></h3>
                    <template v-if="order.party_info">
                        <b>{{ order.party_info.name }}</b>
                        <div class="t-sub">{{ [order.party_info.phone, order.party_info.gstin].filter(Boolean).join(' · ') }}</div>
                        <div v-if="order.party_info.delivery_address" class="t-sub mt">
                            Deliver to: {{ order.party_info.delivery_address.address_line1 }}, {{ order.party_info.delivery_address.city }} {{ order.party_info.delivery_address.pincode }}
                        </div>
                    </template>
                    <div v-else class="muted">Walk-in</div>
                </div>

                <div class="card mt">
                    <dl class="dl">
                        <dt>Subtotal</dt>
                        <dd class="num">{{ formatMoney(order.subtotal) }}</dd>
                        <dt>Discount</dt>
                        <dd class="num">−{{ formatMoney(order.discount_amount) }}</dd>
                        <template v-if="order.delivery_method === 'delivery'">
                            <dt>Delivery</dt>
                            <dd class="num">{{ formatMoney(order.shipping_charge) }}</dd>
                        </template>
                        <dt>GST</dt>
                        <dd class="num">{{ formatMoney(order.tax_total) }}</dd>
                        <dt>Round off</dt>
                        <dd class="num">{{ formatMoney(order.round_off_amount) }}</dd>
                        <dt><b>Total</b></dt>
                        <dd class="num"><b>{{ formatMoney(order.grand_total) }}</b></dd>
                        <dt>Paid</dt>
                        <dd class="num">{{ formatMoney(order.paid_amount) }}</dd>
                        <template v-if="canSeeMoney && order.margin !== null">
                            <dt>Cost</dt>
                            <dd class="num">{{ formatMoney(order.cost_total) }}</dd>
                            <dt>Margin</dt>
                            <dd class="num up">{{ formatMoney(order.margin) }}</dd>
                        </template>
                    </dl>
                </div>

                <CommissionCard
                    v-if="canSeeMoney && order.status === 'confirmed'"
                    :business-id="businessId"
                    :order="order"
                    :can-set="canSeeHistory"
                    @changed="(message) => load().then(() => { notice = message; })"
                />

                <div v-if="payments.length" class="card mt">
                    <h3>Payments</h3>
                    <div v-for="payment in payments" :key="payment.payment_id" class="row between">
                        <span>{{ payment.payment_date }} · {{ payment.method_label }}</span>
                        <span :class="payment.payment_direction === 'received' ? 'up' : 'down'">{{ payment.payment_direction === 'received' ? '+' : '−' }}{{ formatMoney(payment.amount) }}</span>
                    </div>
                </div>
            </div>
        </div>
    </template>

    <component
        :is="PaymentModal"
        v-if="isTakingPayment && PaymentModal"
        :business-id="businessId"
        :order="order"
        :can-backdate="can('payments', 'approve')"
        @saved="onPaid"
        @close="isTakingPayment = false"
    />

    <ReturnModal
        v-if="isReturning"
        :business-id="businessId"
        :order="order"
        @saved="(returnId) => router.push({ path: '/return', query: { business: businessId, id: returnId } })"
        @close="isReturning = false"
    />

    <ConfirmModal
        v-if="isCancelling"
        title="Cancel this order?"
        text="Its stock goes back to the warehouse and the customer no longer owes it. The order number stays used."
        action="Cancel order"
        :is-busy="isBusy"
        @confirm="cancelOrder"
        @cancel="isCancelling = false"
    />
</template>
