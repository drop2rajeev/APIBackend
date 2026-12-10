<script setup>
import { computed, inject, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import { formatMoney, useRequest } from '../request.js';

const STATUSES = { created: ['warn', 'Waiting'], paid: ['ok', 'Paid'], expired: ['', 'Expired'], cancelled: ['', 'Cancelled'] };

const route = useRoute();
const router = useRouter();
const { currentBusiness, can } = inject('shell');
const { error, notice, isBusy, send } = useRequest();

const rows = ref([]);
const nextBeforeId = ref(null);
const isLoading = ref(false);

const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const base = computed(() => `/v1/client/businesses/${businessId.value}/payment-links`);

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
        const json = await authApi(`${base.value}?${query}`);
        rows.value = isMore ? [...rows.value, ...json.data] : json.data;
        nextBeforeId.value = json.meta?.next_before_id ?? null;
    } catch (failure) {
        error.value = failure.message;
    } finally {
        isLoading.value = false;
    }
}

async function cancel(link) {
    const json = await send(`${base.value}/${link.payment_link_id}/cancel`, { method: 'POST' });
    if (json) {
        await load();
        notice.value = json.message;
    }
}

async function copy(link) {
    await navigator.clipboard?.writeText(link.short_url);
    notice.value = 'Link copied.';
}

watch(() => [businessId.value, route.query.status], () => load(), { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Payment links</h1>
            <div class="sub">{{ currentBusiness?.name ?? '…' }} · sent from an order; paid straight into your Razorpay account</div>
        </div>
    </div>

    <AppAlert :message="error" />
    <div v-if="notice" class="alert ok"><AppIcon name="check" /><div class="grow">{{ notice }}</div></div>

    <div class="card flush mt">
        <div class="toolbar">
            <div class="seg" role="radiogroup" aria-label="Status">
                <button type="button" role="radio" :aria-checked="!route.query.status" :class="{ active: !route.query.status }" @click="router.replace({ query: { ...route.query, status: undefined } })">All</button>
                <button v-for="(status, key) in STATUSES" :key="key" type="button" role="radio" :aria-checked="route.query.status === key" :class="{ active: route.query.status === key }" @click="router.replace({ query: { ...route.query, status: key } })">{{ status[1] }}</button>
            </div>
        </div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Sent</th><th>Customer</th><th>Order</th><th class="num">Amount</th><th>Status</th><th>Ends</th><th /></tr></thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.payment_link_id">
                        <td>{{ row.created_at?.slice(0, 10) }}</td>
                        <td>{{ row.party_name }}</td>
                        <td><RouterLink v-if="row.order_id" class="mono" :to="{ path: '/order', query: { business: businessId, id: row.order_id } }">{{ row.order_no }}</RouterLink><span v-else class="t-sub">On account</span></td>
                        <td class="num">{{ formatMoney(row.amount) }}</td>
                        <td><span :class="['badge', STATUSES[row.status]?.[0]]">{{ STATUSES[row.status]?.[1] }}</span></td>
                        <td>{{ row.expires_at?.slice(0, 10) }}</td>
                        <td class="row" style="justify-content: flex-end">
                            <template v-if="row.status === 'created'">
                                <button type="button" class="btn sm ghost" @click="copy(row)">Copy</button>
                                <button v-if="can('payments', 'edit')" type="button" class="btn sm ghost" :disabled="isBusy" @click="cancel(row)">Cancel</button>
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-if="!isLoading && rows.length === 0 && !error" class="muted" style="padding: 16px">No payment links yet. Send one from an order with money due.</p>
        <div v-if="nextBeforeId" class="row" style="justify-content: center; padding: 12px">
            <button type="button" class="btn sm" :disabled="isLoading" @click="load(true)">{{ isLoading ? 'Loading…' : 'Show older' }}</button>
        </div>
    </div>
</template>
