<script setup>
import { computed, inject, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import { formatMoney } from '../request.js';

const TABS = {
    sales: ['Sales', false],
    products: ['Products', false],
    pnl: ['Profit & loss', true],
    gst: ['GST', true],
    'stock-valuation': ['Stock value', true],
    dues: ['Dues', false],
    referrals: ['Referrals', false],
};
const PERIODS = { today: 'Today', '7d': '7 days', '30d': '30 days', month: 'This month', fy: 'This FY', custom: 'Custom' };

const route = useRoute();
const router = useRouter();
const { currentBusiness, access } = inject('shell');

const data = ref(null);
const error = ref('');
const isLoading = ref(false);

const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const canSeeMoney = computed(() => Boolean(access.value?.money));
const tabs = computed(() => Object.entries(TABS).filter(([, [, isMoney]]) => canSeeMoney.value || !isMoney));
const tab = computed(() => (TABS[route.query.tab] && tabs.value.some(([key]) => key === route.query.tab) ? route.query.tab : 'sales'));
const period = computed(() => route.query.period ?? 'month');
const hasPeriod = computed(() => !['stock-valuation', 'dues'].includes(tab.value));

function setQuery(changes) {
    router.replace({ query: { ...route.query, ...changes } });
}

async function load() {
    if (!businessId.value || (period.value === 'custom' && !(route.query.from && route.query.to))) {
        return;
    }

    isLoading.value = true;
    const query = new URLSearchParams({ period: period.value, ...(period.value === 'custom' ? { from: route.query.from, to: route.query.to } : {}) });
    try {
        data.value = (await authApi(`/v1/client/businesses/${businessId.value}/reports/${tab.value}?${query}`)).data;
        error.value = '';
    } catch (failure) {
        data.value = null;
        error.value = failure.message;
    } finally {
        isLoading.value = false;
    }
}

watch(() => [businessId.value, tab.value, period.value, route.query.from, route.query.to], load, { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Reports</h1>
            <div class="sub">{{ currentBusiness?.name ?? '…' }}<template v-if="data && hasPeriod"> · {{ data.from }} to {{ data.to }}</template> · sales without GST, after returns</div>
        </div>
    </div>

    <div class="tabs" role="tablist">
        <button v-for="[key, [label]] in tabs" :key="key" type="button" role="tab" :aria-selected="tab === key" :class="{ active: tab === key }" @click="setQuery({ tab: key })">{{ label }}</button>
    </div>

    <div v-if="hasPeriod" class="row mt" style="flex-wrap: wrap">
        <div class="seg" role="radiogroup" aria-label="Period">
            <button v-for="(label, key) in PERIODS" :key="key" type="button" role="radio" :aria-checked="period === key" :class="{ active: period === key }" @click="setQuery({ period: key })">{{ label }}</button>
        </div>
        <template v-if="period === 'custom'">
            <input :value="route.query.from ?? ''" type="date" aria-label="From" style="width: auto" @change="setQuery({ from: $event.target.value || undefined })">
            <input :value="route.query.to ?? ''" type="date" aria-label="To" style="width: auto" @change="setQuery({ to: $event.target.value || undefined })">
        </template>
    </div>

    <AppAlert :message="error" />
    <p v-if="isLoading && !data" class="muted mt">Loading…</p>

    <template v-if="data">
        <div v-if="tab === 'sales'" class="card flush mt">
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Date</th><th class="num">Orders</th><th class="num">Sales</th><th class="num">GST</th><th class="num">Returns</th><th class="num">Billed</th></tr></thead>
                    <tbody>
                        <tr v-for="row in data.rows" :key="row.date">
                            <td>{{ row.date }}</td><td class="num">{{ row.orders }}</td><td class="num">{{ formatMoney(row.revenue) }}</td><td class="num">{{ formatMoney(row.tax) }}</td><td class="num">{{ formatMoney(row.returns) }}</td><td class="num">{{ formatMoney(row.total) }}</td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr><th>Total</th><th class="num">{{ data.totals.orders }}</th><th class="num">{{ formatMoney(data.totals.revenue) }}</th><th class="num">{{ formatMoney(data.totals.tax) }}</th><th class="num">{{ formatMoney(data.totals.returns) }}</th><th class="num">{{ formatMoney(data.totals.total) }}</th></tr>
                    </tfoot>
                </table>
            </div>
        </div>

        <div v-else-if="tab === 'products'" class="card flush mt">
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Product</th><th class="num">Qty</th><th class="num">Sales</th><template v-if="canSeeMoney"><th class="num">Cost</th><th class="num">Margin</th><th class="num">%</th></template></tr></thead>
                    <tbody>
                        <tr v-for="row in data.rows" :key="row.product_id">
                            <td><RouterLink :to="{ path: '/product', query: { business: businessId, id: row.product_id } }">{{ row.product_name }}</RouterLink></td>
                            <td class="num">{{ Number(row.quantity) }}</td><td class="num">{{ formatMoney(row.revenue) }}</td>
                            <template v-if="canSeeMoney"><td class="num">{{ formatMoney(row.cost) }}</td><td class="num">{{ formatMoney(row.margin) }}</td><td class="num">{{ row.margin_percent ?? '—' }}</td></template>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div v-else-if="tab === 'pnl'" class="card mt" style="max-width: 560px">
            <div class="list">
                <div class="list-item"><div class="grow">Sales (without GST, after returns)</div><b>{{ formatMoney(data.revenue) }}</b></div>
                <div class="list-item"><div class="grow">Cost of goods sold</div><span>− {{ formatMoney(data.cost_of_goods) }}</span></div>
                <div class="list-item"><div class="grow t-main">Gross margin</div><b>{{ formatMoney(data.gross_margin) }}</b></div>
                <div v-for="expense in data.expenses" :key="expense.category ?? 'none'" class="list-item"><div class="grow t-sub">{{ expense.category ?? 'Other expenses' }}</div><span>− {{ formatMoney(expense.total) }}</span></div>
                <div class="list-item"><div class="grow t-sub">Commission</div><span>− {{ formatMoney(data.commission) }}</span></div>
                <div class="list-item"><div class="grow t-main">Net profit</div><b>{{ formatMoney(data.net_profit) }}</b></div>
            </div>
            <p class="t-sub mt">Booked basis: a sale counts when confirmed, whether paid or not. Expenses without their GST.</p>
        </div>

        <div v-else-if="tab === 'gst'" class="grid g-side mt">
            <div v-for="[side, label] in [['output', 'On sales (output)'], ['input', 'On purchases (input)']]" :key="side" class="card flush">
                <h3 style="padding: 12px 16px 0">{{ label }}</h3>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Rate</th><th class="num">Taxable</th><th class="num">GST</th></tr></thead>
                        <tbody><tr v-for="row in data[side]" :key="row.rate"><td>{{ row.rate }}%</td><td class="num">{{ formatMoney(row.taxable) }}</td><td class="num">{{ formatMoney(row.tax) }}</td></tr></tbody>
                    </table>
                </div>
            </div>
            <div class="card">
                <div class="list">
                    <div class="list-item"><div class="grow">Output GST</div><b>{{ formatMoney(data.output_tax) }}</b></div>
                    <div class="list-item"><div class="grow">Input GST (purchases + {{ formatMoney(data.expense_tax) }} on expenses)</div><span>− {{ formatMoney(data.input_tax) }}</span></div>
                    <div class="list-item"><div class="grow t-main">Net GST payable</div><b>{{ formatMoney(data.net_payable) }}</b></div>
                </div>
                <p class="t-sub mt">A guide for filing; check it with your accountant.</p>
            </div>
        </div>

        <template v-else-if="tab === 'stock-valuation'">
            <div class="grid g mt" style="grid-template-columns: repeat(auto-fit, minmax(170px, 1fr))">
                <div class="card kpi"><div class="t-sub">Stock value at cost</div><b>{{ formatMoney(data.total) }}</b></div>
                <div v-for="warehouse in data.warehouses" :key="warehouse.warehouse_id" class="card kpi"><div class="t-sub">{{ warehouse.warehouse_name }}</div><b>{{ formatMoney(warehouse.value) }}</b><div class="t-sub">{{ warehouse.products }} products</div></div>
            </div>
            <div class="card flush mt">
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Product</th><th class="num">In stock</th><th class="num">Cost each</th><th class="num">Value</th></tr></thead>
                        <tbody><tr v-for="row in data.rows" :key="row.product_id"><td>{{ row.product_name }}</td><td class="num">{{ Number(row.quantity) }}</td><td class="num">{{ formatMoney(row.cost_price) }}</td><td class="num">{{ formatMoney(row.value) }}</td></tr></tbody>
                    </table>
                </div>
            </div>
        </template>

        <div v-else-if="tab === 'dues'" class="grid g-side mt">
            <div v-for="[side, label] in [['receivable', 'They owe you'], ['payable', 'You owe']].filter(([side]) => data[side])" :key="side" class="card">
                <div class="row between"><h3>{{ label }}</h3><b>{{ formatMoney(data[`${side}_total`]) }}</b></div>
                <div class="list mt">
                    <RouterLink v-for="party in data[side]" :key="party.party_id" class="list-item" :to="{ path: party.is_supplier && side === 'payable' ? '/vendor' : '/customer', query: { business: businessId, id: party.party_id } }">
                        <div class="grow">{{ party.name }} <span class="t-sub">{{ party.phone ?? '' }}</span></div>
                        <b>{{ formatMoney(party.amount) }}</b>
                    </RouterLink>
                </div>
                <p v-if="!data[side].length" class="muted">Nothing due.</p>
            </div>
        </div>

        <div v-else-if="tab === 'referrals'" class="card flush mt">
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Referrer</th><th class="num">Customers brought</th><th class="num">Their orders</th><th class="num">Their sales</th></tr></thead>
                    <tbody><tr v-for="row in data.rows" :key="row.referrer_party_id"><td>{{ row.referrer_name }}</td><td class="num">{{ row.customers }}</td><td class="num">{{ row.orders }}</td><td class="num">{{ formatMoney(row.revenue) }}</td></tr></tbody>
                </table>
            </div>
            <p v-if="!data.rows.length" class="muted" style="padding: 16px">No customer has a referrer yet. Set "Referred by" on a customer.</p>
        </div>
    </template>
</template>
