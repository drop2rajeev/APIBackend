<script setup>
import { computed, inject, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import { formatMoney, useRequest } from '../request.js';

const STATUSES = { pending: ['', 'Pending'], payable: ['warn', 'Payable'], paid: ['ok', 'Paid'], cancelled: ['', 'Cancelled'] };

const route = useRoute();
const router = useRouter();
const { currentBusiness, can } = inject('shell');
const { error, notice, fieldErrors, isBusy, send } = useRequest();

const rows = ref([]);
const totals = ref({});
const nextBeforeId = ref(null);
const isLoading = ref(false);
const selected = ref([]);
const isPaying = ref(false);
const payment = reactive({ payment_method: 'upi', transaction_reference: '' });

const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const selectedTotal = computed(() => rows.value.filter((row) => selected.value.includes(row.commission_id)).reduce((sum, row) => sum + Number(row.commission_amount), 0));

async function load(isMore = false) {
    if (!businessId.value) {
        return;
    }

    isLoading.value = true;
    const query = new URLSearchParams();
    for (const [key, value] of Object.entries({ status: route.query.status, before_id: isMore ? nextBeforeId.value : null })) {
        if (value) {
            query.set(key, value);
        }
    }

    try {
        const json = await authApi(`/v1/client/businesses/${businessId.value}/commissions?${query}`);
        rows.value = isMore ? [...rows.value, ...json.data] : json.data;
        totals.value = json.meta?.totals ?? {};
        nextBeforeId.value = json.meta?.next_before_id ?? null;
    } catch (failure) {
        error.value = failure.message;
    } finally {
        isLoading.value = false;
    }
}

async function pay() {
    const json = await send(`/v1/client/businesses/${businessId.value}/commissions/pay`, {
        method: 'POST',
        body: { commission_ids: selected.value, payment_method: payment.payment_method, transaction_reference: payment.transaction_reference || null },
    });
    if (json) {
        isPaying.value = false;
        selected.value = [];
        await load();
        notice.value = json.message;
    }
}

watch(() => [businessId.value, route.query.status], () => load(), { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Commissions</h1>
            <div class="sub">{{ currentBusiness?.name ?? '…' }} · set on orders; payable once the order is fully paid</div>
        </div>
        <div v-if="can('payments', 'edit') && selected.length" class="actions">
            <button type="button" class="btn primary" @click="isPaying = true">Pay {{ formatMoney(selectedTotal) }}</button>
        </div>
    </div>

    <AppAlert :message="error" />
    <div v-if="notice" class="alert ok"><AppIcon name="check" /><div class="grow">{{ notice }}</div></div>

    <div class="grid g mt" style="grid-template-columns: repeat(auto-fit, minmax(170px, 1fr))">
        <div v-for="key in ['pending', 'payable', 'paid']" :key="key" class="card kpi">
            <div class="t-sub">{{ STATUSES[key][1] }}</div>
            <b>{{ formatMoney(totals[key]?.total ?? 0) }}</b>
            <div class="t-sub">{{ totals[key]?.commissions ?? 0 }} orders</div>
        </div>
    </div>

    <div class="card flush mt">
        <div class="toolbar">
            <div class="seg" role="radiogroup" aria-label="Status">
                <button type="button" role="radio" :aria-checked="!route.query.status" :class="{ active: !route.query.status }" @click="router.replace({ query: { ...route.query, status: undefined } })">All</button>
                <button
                    v-for="(status, key) in STATUSES"
                    :key="key"
                    type="button"
                    role="radio"
                    :aria-checked="route.query.status === key"
                    :class="{ active: route.query.status === key }"
                    @click="router.replace({ query: { ...route.query, status: key } })"
                >
                    {{ status[1] }}
                </button>
            </div>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th />
                        <th>Order</th>
                        <th>To</th>
                        <th>Basis</th>
                        <th class="num">Amount</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.commission_id">
                        <td><input v-if="row.status === 'payable'" v-model="selected" type="checkbox" :value="row.commission_id" :aria-label="`Select commission of ${row.order_no}`"></td>
                        <td><RouterLink class="mono" :to="{ path: '/order', query: { business: businessId, id: row.order_id } }">{{ row.order_no }}</RouterLink></td>
                        <td>{{ row.party_name }}</td>
                        <td>{{ row.commission_basis === 'fixed' ? 'Fixed' : `${Number(row.commission_rate)}% of ${row.commission_basis === 'profit' ? 'profit' : 'amount'}` }}</td>
                        <td class="num">{{ formatMoney(row.commission_amount) }}</td>
                        <td><span :class="['badge', STATUSES[row.status]?.[0]]">{{ STATUSES[row.status]?.[1] }}</span></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-if="!isLoading && rows.length === 0 && !error" class="muted" style="padding: 16px">No commissions for this filter.</p>
        <div v-if="nextBeforeId" class="row" style="justify-content: center; padding: 12px">
            <button type="button" class="btn sm" :disabled="isLoading" @click="load(true)">{{ isLoading ? 'Loading…' : 'Show older' }}</button>
        </div>
    </div>

    <div v-if="isPaying" class="modal-back" @click.self="isPaying = false">
        <form class="modal" role="dialog" aria-modal="true" aria-labelledby="pay-title" style="width: min(420px, 100%)" novalidate @submit.prevent="pay">
            <h2 id="pay-title">Pay {{ selected.length }} commission{{ selected.length > 1 ? 's' : '' }} · {{ formatMoney(selectedTotal) }}</h2>
            <AppAlert :message="fieldErrors.commission_ids?.[0] ?? ''" />
            <div class="field mt">
                <label for="pay-method">Method</label>
                <select id="pay-method" v-model="payment.payment_method">
                    <option value="cash">Cash</option>
                    <option value="upi">UPI</option>
                    <option value="bank">Bank transfer</option>
                    <option value="other">Other</option>
                </select>
            </div>
            <div class="field mt">
                <label for="pay-reference">UTR / reference <span class="faint">(optional)</span></label>
                <input id="pay-reference" v-model="payment.transaction_reference" maxlength="100">
            </div>
            <div class="row mt" style="justify-content: flex-end">
                <button type="button" class="btn" :disabled="isBusy" @click="isPaying = false">Cancel</button>
                <button type="submit" class="btn primary" :disabled="isBusy">Pay</button>
            </div>
        </form>
    </div>
</template>
