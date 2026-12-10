<script setup>
import { computed, reactive, ref } from 'vue';
import { authApi } from '../api.js';
import { today, useRequest } from '../request.js';
import AppAlert from './AppAlert.vue';

// Record one payment: against a preset bill (purchase or order), or on account for a customer / vendor picked here.
const props = defineProps({
    businessId: { type: Number, required: true },
    direction: { type: String, default: 'received' },
    purchase: { type: Object, default: null },
    order: { type: Object, default: null },
    canBackdate: { type: Boolean, default: false },
    canPayOut: { type: Boolean, default: false },
});

const emit = defineEmits(['saved', 'close']);

const METHODS = [
    ['cash', 'Cash'],
    ['upi', 'UPI'],
    ['card', 'Card'],
    ['bank', 'Bank transfer'],
    ['other', 'Other'],
];

const { error, fieldErrors, isBusy, send } = useRequest();

// One key per open box: a double click or a retry after a timeout records the payment once.
const idempotencyKey = crypto.randomUUID();
const partySearch = ref('');
const partyMatches = ref([]);
const party = ref(null);

const billOf = props.purchase
    ? { type: 'purchase', id: props.purchase.purchase_id, number: props.purchase.purchase_no, party: props.purchase.vendor_name, direction: 'paid', record: props.purchase }
    : props.order ? { type: 'order', id: props.order.order_id, number: props.order.order_no, party: props.order.customer_name, direction: 'received', record: props.order } : null;
const due = computed(() => (billOf ? Number(billOf.record.grand_total) - Number(billOf.record.paid_amount) : null));

const form = reactive({
    payment_direction: billOf?.direction ?? props.direction,
    amount: due.value ?? '',
    payment_method: 'cash',
    transaction_reference: '',
    payment_date: today(),
    remarks: '',
});

function hintOf(field) {
    return fieldErrors.value[field]?.[0] ?? '';
}

async function findParties() {
    const query = partySearch.value.trim();
    const list = form.payment_direction === 'paid' ? 'vendors' : 'customers';
    const json = query ? await authApi(`/v1/client/businesses/${props.businessId}/${list}?q=${encodeURIComponent(query)}`).catch(() => null) : null;
    partyMatches.value = json?.data.slice(0, 8) ?? [];
}

async function save() {
    const body = {
        ...form,
        transaction_reference: form.transaction_reference || null,
        remarks: form.remarks || null,
        idempotency_key: idempotencyKey,
        ...(billOf
            ? { reference_type: billOf.type, reference_id: billOf.id }
            : { party_id: party.value?.party_id ?? null }),
    };

    const json = await send(`/v1/client/businesses/${props.businessId}/payments`, { method: 'POST', body });
    if (json) {
        emit('saved', json.message);
    }
}
</script>

<template>
    <div class="modal-back" @click.self="emit('close')">
        <form class="modal" role="dialog" aria-modal="true" aria-labelledby="payment-title" style="width: min(520px, 100%)" novalidate @submit.prevent="save">
            <div class="row between">
                <h2 id="payment-title">{{ billOf ? `${billOf.direction === 'paid' ? 'Pay' : 'Receive for'} ${billOf.number}` : 'Record payment' }}</h2>
                <button type="button" class="btn sm ghost" aria-label="Close" @click="emit('close')">✕</button>
            </div>

            <AppAlert :message="error" />

            <div class="form-grid mt">
                <div v-if="!billOf && canPayOut" class="field full">
                    <div class="seg" role="radiogroup" aria-label="Direction">
                        <button type="button" role="radio" :aria-checked="form.payment_direction === 'received'" :class="{ active: form.payment_direction === 'received' }" @click="form.payment_direction = 'received'; party = null">Money in</button>
                        <button type="button" role="radio" :aria-checked="form.payment_direction === 'paid'" :class="{ active: form.payment_direction === 'paid' }" @click="form.payment_direction = 'paid'; party = null">Money out</button>
                    </div>
                </div>

                <div v-if="billOf" class="field full">
                    <label>{{ billOf.type === 'purchase' ? 'Vendor' : 'Customer' }}</label>
                    <b>{{ billOf.party }}</b>
                    <div class="hint">{{ due.toFixed(2) }} still due.</div>
                </div>
                <div v-else :class="['field', 'full', { err: hintOf('party_id') }]">
                    <label for="payment-party">{{ form.payment_direction === 'paid' ? 'Vendor' : 'Customer' }} <span class="faint">(on account)</span></label>
                    <div v-if="party" class="row">
                        <b class="grow">{{ party.name }}</b>
                        <button type="button" class="btn sm ghost" @click="party = null">Change</button>
                    </div>
                    <template v-else>
                        <input id="payment-party" v-model="partySearch" type="search" placeholder="Name or mobile…" @input="findParties">
                        <div class="list">
                            <button v-for="match in partyMatches" :key="match.party_id" type="button" class="list-item" style="width: 100%; text-align: left" @click="party = match; partyMatches = []">
                                {{ match.name }} <span class="t-sub">{{ match.phone ?? '' }}</span>
                            </button>
                        </div>
                    </template>
                    <div v-if="hintOf('party_id')" class="hint">{{ hintOf('party_id') }}</div>
                </div>

                <div :class="['field', { err: hintOf('amount') }]">
                    <label for="payment-amount">Amount</label>
                    <input id="payment-amount" v-model="form.amount" type="number" min="0.01" step="0.01" required>
                    <div v-if="hintOf('amount')" class="hint">{{ hintOf('amount') }}</div>
                </div>

                <div class="field">
                    <label for="payment-method">Method</label>
                    <select id="payment-method" v-model="form.payment_method">
                        <option v-for="[value, label] in METHODS" :key="value" :value="value">{{ label }}</option>
                    </select>
                </div>

                <div class="field">
                    <label for="payment-reference">UTR / cheque no. <span class="faint">(optional)</span></label>
                    <input id="payment-reference" v-model="form.transaction_reference" maxlength="100">
                </div>

                <div :class="['field', { err: hintOf('payment_date') }]">
                    <label for="payment-date">Date</label>
                    <input id="payment-date" v-model="form.payment_date" type="date" :max="today()" :disabled="!canBackdate">
                    <div v-if="hintOf('payment_date')" class="hint">{{ hintOf('payment_date') }}</div>
                </div>

                <div class="field full">
                    <label for="payment-remarks">Note <span class="faint">(optional)</span></label>
                    <input id="payment-remarks" v-model="form.remarks" maxlength="255">
                </div>
            </div>

            <div class="row mt" style="justify-content: flex-end">
                <button type="button" class="btn" :disabled="isBusy" @click="emit('close')">Cancel</button>
                <button type="submit" class="btn primary" :disabled="isBusy">{{ isBusy ? 'Saving…' : 'Record payment' }}</button>
            </div>
        </form>
    </div>
</template>
