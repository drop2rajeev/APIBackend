<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import { formatMoney } from '../request.js';
import AppAlert from './AppAlert.vue';

// Today's numbers on Home: this business or all businesses (?scope=all), period in ?period=; money cards only when the API sends them.
const props = defineProps({
    businessId: { type: Number, required: true },
    hasSeveralBusinesses: { type: Boolean, default: false },
});

const PERIODS = { today: 'Today', '7d': '7 days', '30d': '30 days', month: 'This month', fy: 'This FY' };

const route = useRoute();
const router = useRouter();
const data = ref(null);
const error = ref('');

const period = computed(() => route.query.period ?? 'today');
const isAll = computed(() => route.query.scope === 'all');
const peak = computed(() => Math.max(1, ...(data.value?.by_day ?? []).map((day) => day.revenue)));

function setQuery(changes) {
    router.replace({ query: { ...route.query, ...changes } });
}

async function load() {
    const query = new URLSearchParams({ period: period.value, ...(isAll.value ? {} : { business_id: props.businessId }) });
    try {
        data.value = (await authApi(`/v1/client/dashboard?${query}`)).data;
        error.value = '';
    } catch (failure) {
        error.value = failure.message;
    }
}

watch(() => [props.businessId, period.value, isAll.value], load, { immediate: true });
</script>

<template>
    <div class="row between mt">
        <div class="seg" role="radiogroup" aria-label="Period">
            <button v-for="(label, key) in PERIODS" :key="key" type="button" role="radio" :aria-checked="period === key" :class="{ active: period === key }" @click="setQuery({ period: key })">{{ label }}</button>
        </div>
        <div v-if="hasSeveralBusinesses" class="seg" role="radiogroup" aria-label="Businesses">
            <button type="button" role="radio" :aria-checked="!isAll" :class="{ active: !isAll }" @click="setQuery({ scope: undefined })">This business</button>
            <button type="button" role="radio" :aria-checked="isAll" :class="{ active: isAll }" @click="setQuery({ scope: 'all' })">All businesses</button>
        </div>
    </div>
    <AppAlert :message="error" />

    <template v-if="data">
        <div class="grid g mt" style="grid-template-columns: repeat(auto-fit, minmax(170px, 1fr))">
            <div class="card kpi">
                <div class="t-sub">Sales (without GST)</div>
                <b>{{ formatMoney(data.sales.revenue) }}</b>
                <div class="t-sub">{{ data.sales.orders }} orders<template v-if="data.sales.returns"> · {{ formatMoney(data.sales.returns) }} returned</template></div>
            </div>
            <div v-if="data.margin !== undefined" class="card kpi">
                <div class="t-sub">Margin</div>
                <b>{{ formatMoney(data.margin) }}</b>
                <div class="t-sub">{{ data.margin_percent ?? 0 }}%</div>
            </div>
            <div v-if="data.net_profit !== undefined" class="card kpi">
                <div class="t-sub">Net profit</div>
                <b>{{ formatMoney(data.net_profit) }}</b>
                <div class="t-sub">after {{ formatMoney(data.expenses) }} expenses</div>
            </div>
            <div class="card kpi">
                <div class="t-sub">Customers owe</div>
                <b>{{ formatMoney(data.receivable) }}</b>
                <div v-if="data.payable !== undefined" class="t-sub">You owe {{ formatMoney(data.payable) }}</div>
            </div>
            <div class="card kpi">
                <div class="t-sub">Low stock</div>
                <b>{{ data.low_stock }}</b>
                <div class="t-sub">{{ data.held_bills }} held bills</div>
            </div>
            <div v-if="data.commission_payable" class="card kpi">
                <div class="t-sub">Commission due</div>
                <b>{{ formatMoney(data.commission_payable) }}</b>
            </div>
        </div>

        <div class="grid g-side mt">
            <div class="card">
                <h3>Sales by day</h3>
                <div v-if="data.by_day.length" class="row mt" style="align-items: flex-end; gap: 4px; height: 120px">
                    <div
                        v-for="day in data.by_day"
                        :key="day.date"
                        class="grow"
                        :title="`${day.date}: ${formatMoney(day.revenue)}`"
                        :style="{ height: `${Math.max(2, (Math.max(0, day.revenue) / peak) * 100)}%`, background: 'var(--brand)', borderRadius: '3px 3px 0 0' }"
                    />
                </div>
                <p v-else class="muted mt">No sales in this period.</p>
            </div>
            <div class="card">
                <h3>Best sellers</h3>
                <div class="list mt">
                    <div v-for="product in data.top_products" :key="product.product_id" class="list-item">
                        <div class="grow">{{ product.product_name }} <span class="t-sub">× {{ Number(product.quantity) }}</span></div>
                        <b>{{ formatMoney(product.revenue) }}</b>
                    </div>
                </div>
                <p v-if="!data.top_products.length" class="muted">Nothing sold yet.</p>
            </div>
        </div>
    </template>
</template>
