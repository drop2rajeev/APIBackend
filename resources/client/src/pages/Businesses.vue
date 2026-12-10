<script setup>
import { computed } from 'vue';
import { businesses, formatDate, initialsOf, PLAN_LABELS } from '../businesses.js';
import AppIcon from '../components/AppIcon.vue';
import CopyButton from '../components/CopyButton.vue';

const BADGES = { trial: 'warn', active: 'ok', expired: 'bad', awaiting_plan: '' };

// The shell already loaded the list: this page makes no request of its own.
const list = computed(() => businesses.value ?? []);

const warehouseTotal = computed(() => {
    return list.value.reduce((total, business) => total + (business.warehouse_count ?? 0), 0);
});

const endingTrials = computed(() => list.value.filter(isTrialEnding));

function isTrialEnding(business) {
    return business.subscription.status === 'trial' && business.subscription.days_left <= 7;
}

function needsPlan(business) {
    return ['awaiting_plan', 'expired'].includes(business.subscription.status);
}

function plural(count, one, many) {
    return `${count} ${count === 1 ? one : many}`;
}

function endsOn(business) {
    return business.subscription.ends_at ? formatDate(business.subscription.ends_at) : '—';
}
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Businesses</h1>
            <div class="sub">
                {{ plural(list.length, 'business', 'businesses') }} · {{ plural(warehouseTotal, 'warehouse', 'warehouses') }}
            </div>
        </div>
        <div class="actions">
            <RouterLink class="btn primary" to="/onboarding?step=business">
                <AppIcon name="plus" />Add business
            </RouterLink>
        </div>
    </div>

    <div v-for="business in endingTrials" :key="`trial-${business.business_id}`" class="alert warn">
        <AppIcon name="clock" />
        <div class="grow">
            <b>{{ business.name }}</b> trial ends in {{ plural(business.subscription.days_left, 'day', 'days') }}
            ({{ endsOn(business) }}). After that it becomes read-only; your data stays.
        </div>
    </div>

    <div class="grid g2">
        <div
            v-for="business in list"
            :key="business.business_id"
            class="card"
            :style="needsPlan(business) ? 'border-color: var(--warn)' : ''"
        >
            <div class="row">
                <img v-if="business.logo_url" class="biz-logo" :src="business.logo_url" :alt="`${business.name} logo`">
                <div v-else class="biz-logo">{{ initialsOf(business.name) }}</div>
                <div class="grow" style="flex: 1">
                    <h2>
                        {{ business.name }}
                        <CopyButton
                            button-class="badge mono"
                            :text="business.business_code"
                            :label="business.business_code"
                            style="cursor: pointer"
                        />
                    </h2>
                    <div class="t-sub">{{ business.business_type_label }} · GSTIN {{ business.gstin ?? '—' }}</div>
                </div>
                <span :class="['badge', BADGES[business.subscription.status]]">
                    {{ PLAN_LABELS[business.subscription.status] }}
                </span>
            </div>

            <div class="biz-stats">
                <div><span>Warehouses</span><b>{{ business.warehouse_count }}</b></div>
                <div><span>Days left</span><b :class="{ down: isTrialEnding(business) }">{{ business.subscription.days_left }}</b></div>
                <div><span>Ends</span><b>{{ endsOn(business) }}</b></div>
            </div>

            <div class="row">
                <RouterLink class="btn sm primary" :to="{ path: '/', query: { business: business.business_id } }">
                    <AppIcon name="home" />Open
                </RouterLink>
                <RouterLink class="btn sm" :to="{ path: '/business', query: { business: business.business_id } }">
                    <AppIcon name="settings" />Settings
                </RouterLink>
                <RouterLink
                    v-if="needsPlan(business)"
                    class="btn sm"
                    style="margin-left: auto"
                    :to="{ path: '/onboarding', query: { step: 'plan', business: business.business_id } }"
                >
                    Choose plan
                </RouterLink>
            </div>
        </div>

        <RouterLink class="card add-card" to="/onboarding?step=business">
            <div>
                <AppIcon name="plus" />
                <h3 class="mt-s" style="color: var(--text)">Add another business</h3>
                <p class="muted" style="max-width: 320px; margin: 6px auto 0">Each business gets its own code, warehouse and plan.</p>
            </div>
        </RouterLink>
    </div>
</template>
