<script setup>
import { computed, inject, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import { formatMoney, formatQuantity, useRequest } from '../request.js';
import { REFUND_METHODS, RETURN_STATUSES } from '../returns.js';

// One return: its lines priced from the sale, and the next step of its flow for whoever may take it.
const route = useRoute();
const { currentBusiness, access, can } = inject('shell');
const { error, notice, fieldErrors, isBusy, send } = useRequest();

const returnRow = ref(null);
const refund = reactive({ refund_method: 'cash', transaction_reference: '' });

const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const basePath = computed(() => `/v1/client/businesses/${businessId.value}/returns/${route.query.id}`);
const canSeeMoney = computed(() => Boolean(access.value?.money));
const refundMethods = computed(() => (returnRow.value?.customer_party_id ? REFUND_METHODS : { cash: REFUND_METHODS.cash, bank: REFUND_METHODS.bank }));

async function load() {
    if (businessId.value && route.query.id) {
        const json = await send(basePath.value);
        returnRow.value = json?.data ?? null;
    }
}

async function step(action, body = undefined) {
    const json = await send(`${basePath.value}/${action}`, { method: 'POST', body });
    if (json) {
        returnRow.value = json.data;
    }
}

watch(() => [businessId.value, route.query.id], load, { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <div class="crumbs">
                <RouterLink :to="{ path: '/returns', query: { business: businessId } }">Returns</RouterLink>
            </div>
            <h1>Return <span v-if="returnRow" class="mono">of {{ returnRow.sale_order_no }}</span></h1>
            <div v-if="returnRow" class="sub">
                {{ returnRow.customer_name }} · {{ returnRow.order_date }} · {{ returnRow.return_reason }}
                <span :class="['badge', RETURN_STATUSES[returnRow.return_status]?.[0]]">{{ RETURN_STATUSES[returnRow.return_status]?.[1] }}</span>
            </div>
        </div>
        <div v-if="returnRow" class="actions">
            <RouterLink class="btn" :to="{ path: '/order', query: { business: businessId, id: returnRow.parent_order_id } }">Open sale</RouterLink>
            <template v-if="can('orders', 'approve') && ['requested', 'approved'].includes(returnRow.return_status)">
                <button type="button" class="btn danger" :disabled="isBusy" @click="step('reject')">Reject</button>
            </template>
            <button v-if="can('orders', 'approve') && returnRow.return_status === 'requested'" type="button" class="btn primary" :disabled="isBusy" @click="step('approve')">Approve</button>
            <button v-if="can('orders', 'edit') && returnRow.return_status === 'approved'" type="button" class="btn primary" :disabled="isBusy" @click="step('receive')">Goods received</button>
        </div>
    </div>

    <AppAlert :message="error" />
    <div v-if="notice" class="alert ok"><AppIcon name="check" /><div class="grow">{{ notice }}</div></div>
    <div v-if="returnRow?.return_status === 'requested' && !can('orders', 'approve')" class="alert">
        <AppIcon name="lock" /><div class="grow">Waiting for someone with Approve on Orders.</div>
    </div>

    <div v-if="returnRow" class="grid g-side">
        <div class="card flush">
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th class="num">Quantity</th>
                            <th class="num">Value</th>
                            <th>Back on shelf</th>
                            <th v-if="canSeeMoney" class="num">Cost back</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="item in returnRow.items" :key="item.order_item_id">
                            <td>{{ item.product_name }}</td>
                            <td class="num">{{ formatQuantity(item.quantity) }} {{ item.unit }}</td>
                            <td class="num">{{ formatMoney(Number(item.line_total) + Number(item.tax_amount)) }}</td>
                            <td>{{ item.is_restocked ? 'Yes' : 'Written off' }}</td>
                            <td v-if="canSeeMoney" class="num">{{ formatMoney(item.unit_cost * item.quantity) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div>
            <div class="card">
                <dl class="dl">
                    <dt>Without GST</dt>
                    <dd class="num">{{ formatMoney(returnRow.subtotal - returnRow.discount_amount) }}</dd>
                    <dt>GST</dt>
                    <dd class="num">{{ formatMoney(returnRow.tax_total) }}</dd>
                    <dt><b>Value</b></dt>
                    <dd class="num"><b>{{ formatMoney(returnRow.grand_total) }}</b></dd>
                    <template v-if="returnRow.refund_method">
                        <dt>Refunded by</dt>
                        <dd>{{ REFUND_METHODS[returnRow.refund_method] ?? returnRow.refund_method }}</dd>
                    </template>
                </dl>
            </div>

            <form v-if="can('orders', 'edit') && returnRow.return_status === 'received'" class="card mt" novalidate @submit.prevent="step('refund', { ...refund, transaction_reference: refund.transaction_reference || null })">
                <h3>Refund</h3>
                <div :class="['field', { err: fieldErrors.refund_method }]">
                    <label for="refund-method">How</label>
                    <select id="refund-method" v-model="refund.refund_method">
                        <option v-for="(label, value) in refundMethods" :key="value" :value="value">{{ label }}</option>
                    </select>
                    <div class="hint">{{ fieldErrors.refund_method?.[0] ?? `${formatMoney(returnRow.sale_paid_amount)} was paid on the sale.` }}</div>
                </div>
                <div v-if="refund.refund_method === 'bank'" class="field mt">
                    <label for="refund-utr">UTR <span class="faint">(optional)</span></label>
                    <input id="refund-utr" v-model="refund.transaction_reference" maxlength="100">
                </div>
                <button type="submit" class="btn primary mt" :disabled="isBusy">Refund {{ formatMoney(returnRow.grand_total) }}</button>
            </form>
        </div>
    </div>
</template>
