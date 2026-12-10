<script setup>
import { computed, inject, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import ConfirmModal from '../components/ConfirmModal.vue';
import PaymentModal from '../components/PaymentModal.vue';
import { formatMoney, useRequest } from '../request.js';

const route = useRoute();
const router = useRouter();
const { currentBusiness, access, can } = inject('shell');
const { error, notice, isBusy, send } = useRequest();

const rows = ref([]);
const summary = ref(null);
const nextBeforeId = ref(null);
const isLoading = ref(false);
const isRecording = ref(false);
const reversing = ref(null);

const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const canSeeMoney = computed(() => Boolean(access.value?.money));

function setQuery(changes) {
    router.replace({ query: { ...route.query, ...changes } });
}

function queryOf(isMore) {
    const query = new URLSearchParams();
    const filters = { direction: route.query.direction, method: route.query.method, from: route.query.from, to: route.query.to, before_id: isMore ? nextBeforeId.value : null };
    for (const [key, value] of Object.entries(filters)) {
        if (value) {
            query.set(key, value);
        }
    }

    return query;
}

async function load(isMore = false) {
    if (!businessId.value) {
        return;
    }

    isLoading.value = true;
    const base = `/v1/client/businesses/${businessId.value}/payments`;

    try {
        const [list, totals] = await Promise.all([
            authApi(`${base}?${queryOf(isMore)}`),
            isMore ? Promise.resolve(null) : authApi(`${base}/summary?${new URLSearchParams({ ...(route.query.from ? { from: route.query.from } : {}), ...(route.query.to ? { to: route.query.to } : {}) })}`),
        ]);
        rows.value = isMore ? [...rows.value, ...list.data] : list.data;
        nextBeforeId.value = list.meta?.next_before_id ?? null;
        summary.value = totals?.data ?? summary.value;
    } catch (failure) {
        error.value = failure.message;
    } finally {
        isLoading.value = false;
    }
}

function onSaved(message) {
    isRecording.value = false;
    notice.value = message;
    load();
}

async function reverse() {
    const json = await send(`/v1/client/businesses/${businessId.value}/payments/${reversing.value.payment_id}/reverse`, { method: 'POST' });
    reversing.value = null;
    if (json) {
        load();
    }
}

watch(() => [businessId.value, route.query.direction, route.query.method, route.query.from, route.query.to], () => load(), { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Payments</h1>
            <div class="sub">{{ currentBusiness?.name ?? '…' }} · money in{{ canSeeMoney ? ' and out' : '' }}; a mistake is reversed, never edited</div>
        </div>
        <div v-if="can('payments', 'edit')" class="actions">
            <button type="button" class="btn primary" @click="isRecording = true"><AppIcon name="plus" />Record payment</button>
        </div>
    </div>

    <AppAlert :message="error" />
    <div v-if="notice" class="alert ok"><AppIcon name="check" /><div class="grow">{{ notice }}</div></div>

    <div v-if="summary" class="grid g mt" style="grid-template-columns: repeat(auto-fit, minmax(180px, 1fr))">
        <div class="card kpi"><div class="t-sub">Money in</div><b class="up">{{ formatMoney(summary.received) }}</b></div>
        <template v-if="canSeeMoney">
            <div class="card kpi"><div class="t-sub">Money out</div><b class="down">{{ formatMoney(summary.paid) }}</b></div>
            <div class="card kpi"><div class="t-sub">Net</div><b>{{ formatMoney(summary.net) }}</b></div>
        </template>
    </div>

    <div class="card flush mt">
        <div class="toolbar">
            <select v-if="canSeeMoney" :value="route.query.direction ?? ''" aria-label="Direction" style="width: auto" @change="setQuery({ direction: $event.target.value || undefined })">
                <option value="">In and out</option>
                <option value="received">Money in</option>
                <option value="paid">Money out</option>
            </select>
            <select :value="route.query.method ?? ''" aria-label="Method" style="width: auto" @change="setQuery({ method: $event.target.value || undefined })">
                <option value="">Any method</option>
                <option v-for="method in summary?.by_method ?? []" :key="`${method.direction}-${method.method}`" :value="method.method">{{ method.method_label }}</option>
            </select>
            <input :value="route.query.from ?? ''" type="date" aria-label="From" style="width: auto" @change="setQuery({ from: $event.target.value || undefined })">
            <input :value="route.query.to ?? ''" type="date" aria-label="To" style="width: auto" @change="setQuery({ to: $event.target.value || undefined })">
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Party</th>
                        <th>For</th>
                        <th>Method</th>
                        <th class="num">Amount</th>
                        <th>By</th>
                        <th v-if="can('payments', 'approve')" />
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.payment_id">
                        <td class="nowrap">{{ row.payment_date }}</td>
                        <td>{{ row.party_name ?? '—' }}</td>
                        <td>
                            {{ row.reference_label ?? '—' }}
                            <span v-if="row.reversed_payment_id" class="badge warn">Reversal</span>
                        </td>
                        <td>
                            {{ row.method_label }}
                            <div v-if="row.transaction_reference" class="t-sub mono">{{ row.transaction_reference }}</div>
                        </td>
                        <td :class="['num', row.payment_direction === 'received' ? 'up' : 'down']">
                            {{ row.payment_direction === 'received' ? '+' : '−' }}{{ formatMoney(row.amount) }}
                        </td>
                        <td>{{ row.user?.name ?? 'System' }}</td>
                        <td v-if="can('payments', 'approve')" class="num">
                            <button v-if="!row.reversed_payment_id" type="button" class="btn sm" @click="reversing = row">Reverse</button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p v-if="!isLoading && rows.length === 0" class="muted" style="padding: 16px">No payments for these filters.</p>

        <div v-if="nextBeforeId" class="row" style="justify-content: center; padding: 12px">
            <button type="button" class="btn sm" :disabled="isLoading" @click="load(true)">{{ isLoading ? 'Loading…' : 'Show older' }}</button>
        </div>
    </div>

    <PaymentModal
        v-if="isRecording && businessId"
        :business-id="businessId"
        :can-pay-out="canSeeMoney"
        :can-backdate="can('payments', 'approve')"
        @saved="onSaved"
        @close="isRecording = false"
    />

    <ConfirmModal
        v-if="reversing"
        :title="`Reverse ${formatMoney(reversing.amount)}?`"
        text="An opposite payment is added; balances and the bill go back. The original stays in the list."
        action="Reverse"
        :is-busy="isBusy"
        @confirm="reverse"
        @cancel="reversing = null"
    />
</template>
