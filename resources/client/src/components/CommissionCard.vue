<script setup>
import { computed, reactive, ref } from 'vue';
import { authApi } from '../api.js';
import { formatMoney, useRequest } from '../request.js';
import AppAlert from './AppAlert.vue';

// Internal commission of one order: who gets it and how much; shown to money viewers, set by the owner or a partner. Never printed.
const props = defineProps({
    businessId: { type: Number, required: true },
    order: { type: Object, required: true },
    canSet: { type: Boolean, default: false },
});

const emit = defineEmits(['changed']);

const BASES = { fixed: 'Fixed ₹', order_amount: '% of amount', profit: '% of profit' };
const STATUS_LABELS = { pending: 'Pending · order not fully paid', payable: 'Payable', paid: 'Paid' };

const { error, fieldErrors, isBusy, send } = useRequest();
const isEditing = ref(false);
const partySearch = ref('');
const partyMatches = ref([]);
const form = reactive({ party: null, commission_basis: 'fixed', commission_amount: '', commission_rate: '' });

const commission = computed(() => props.order.commission);
const revenue = computed(() => Number(props.order.subtotal) - Number(props.order.discount_amount));
const preview = computed(() => {
    if (form.commission_basis === 'fixed') {
        return Number(form.commission_amount || 0);
    }
    const base = form.commission_basis === 'profit' ? revenue.value - Number(props.order.cost_total) : revenue.value;

    return Math.round(base * Number(form.commission_rate || 0)) / 100;
});

function startEdit() {
    Object.assign(form, {
        party: commission.value ? { party_id: commission.value.party_id, name: 'Current party' } : null,
        commission_basis: commission.value?.commission_basis ?? 'fixed',
        commission_amount: commission.value?.commission_basis === 'fixed' ? commission.value.commission_amount : '',
        commission_rate: commission.value?.commission_rate ?? '',
    });
    isEditing.value = true;
}

async function findParties() {
    const query = partySearch.value.trim();
    const json = query ? await authApi(`/v1/client/businesses/${props.businessId}/customers?q=${encodeURIComponent(query)}`).catch(() => null) : null;
    partyMatches.value = json?.data.slice(0, 8) ?? [];
}

async function save() {
    const fixed = form.commission_basis === 'fixed';
    const json = await send(`/v1/client/businesses/${props.businessId}/orders/${props.order.order_id}/commission`, {
        method: 'PUT',
        body: {
            party_id: form.party?.party_id ?? null,
            commission_basis: form.commission_basis,
            commission_amount: fixed ? form.commission_amount : null,
            commission_rate: fixed ? null : form.commission_rate,
        },
    });
    if (json) {
        isEditing.value = false;
        emit('changed', json.message);
    }
}

async function remove() {
    const json = await send(`/v1/client/businesses/${props.businessId}/orders/${props.order.order_id}/commission`, { method: 'DELETE' });
    if (json) {
        emit('changed', json.message);
    }
}
</script>

<template>
    <div class="card mt">
        <div class="row between">
            <h3>Commission <span class="t-sub">internal · never printed</span></h3>
            <button v-if="canSet && !isEditing && commission?.status !== 'paid'" type="button" class="btn sm" @click="startEdit">{{ commission ? 'Change' : 'Add' }}</button>
        </div>
        <AppAlert :message="error" />

        <template v-if="!isEditing">
            <div v-if="commission">
                <b>{{ formatMoney(commission.commission_amount) }}</b>
                <span class="t-sub">· {{ BASES[commission.commission_basis] }}{{ commission.commission_rate ? ` ${Number(commission.commission_rate)}%` : '' }}</span>
                <div class="t-sub">{{ STATUS_LABELS[commission.status] }}</div>
                <button v-if="canSet && commission.status !== 'paid'" type="button" class="btn sm ghost mt" :disabled="isBusy" @click="remove">Remove</button>
            </div>
            <p v-else class="muted">None.</p>
        </template>

        <form v-else novalidate @submit.prevent="save">
            <div :class="['field', { err: fieldErrors.party_id }]">
                <label for="commission-party">To</label>
                <div v-if="form.party" class="row">
                    <b class="grow">{{ form.party.name }}</b>
                    <button type="button" class="btn sm ghost" @click="form.party = null">Change</button>
                </div>
                <template v-else>
                    <input id="commission-party" v-model="partySearch" type="search" placeholder="Customer or referrer…" @input="findParties">
                    <div class="list">
                        <button v-for="match in partyMatches" :key="match.party_id" type="button" class="list-item" style="width: 100%; text-align: left" @click="form.party = match; partyMatches = []">
                            {{ match.name }} <span class="t-sub">{{ match.phone ?? '' }}</span>
                        </button>
                    </div>
                </template>
                <div v-if="fieldErrors.party_id" class="hint">{{ fieldErrors.party_id[0] }}</div>
            </div>
            <div class="seg mt" role="radiogroup" aria-label="Basis">
                <button v-for="(label, key) in BASES" :key="key" type="button" role="radio" :aria-checked="form.commission_basis === key" :class="{ active: form.commission_basis === key }" @click="form.commission_basis = key">{{ label }}</button>
            </div>
            <div class="field mt">
                <input v-if="form.commission_basis === 'fixed'" v-model="form.commission_amount" type="number" min="0.01" step="0.01" placeholder="Amount" aria-label="Commission amount">
                <input v-else v-model="form.commission_rate" type="number" min="0.01" max="100" step="0.01" placeholder="Percent" aria-label="Commission percent">
                <div class="hint">{{ fieldErrors.commission_amount?.[0] ?? fieldErrors.commission_rate?.[0] ?? `Works out to ${formatMoney(preview)}.` }}</div>
            </div>
            <div class="row mt" style="justify-content: flex-end">
                <button type="button" class="btn sm" @click="isEditing = false">Cancel</button>
                <button type="submit" class="btn sm primary" :disabled="isBusy">Save</button>
            </div>
        </form>
    </div>
</template>
