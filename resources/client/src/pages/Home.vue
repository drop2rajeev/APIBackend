<script setup>
import { computed, inject } from 'vue';
import { formatDate, PLAN_LABELS } from '../businesses.js';
import AppIcon from '../components/AppIcon.vue';
import DashboardPanel from '../components/DashboardPanel.vue';

const LEVEL_LABELS = {
    view: 'View',
    edit: 'Edit',
    approve: 'Approve',
};

// Shown until each area's own page exists; keys match the API's areas.
const AREA_LABELS = {
    sales: 'Sales & held bills',
    orders: 'Orders & returns',
    customers: 'Customers',
    products: 'Products & labels',
    stock: 'Stock',
    purchases: 'Purchases',
    vendors: 'Vendors',
    payments: 'Payments & links',
    expenses: 'Expenses',
    reports: 'Reports',
    staff: 'Staff',
    settings: 'Business settings',
};

const { person, workplace, currentBusiness, can } = inject('shell');

const hasSeveralBusinesses = computed(() => (workplace.value?.businesses?.length ?? 0) > 1);

const firstName = computed(() => person.value?.name?.split(' ')[0] ?? '');
const isOwner = computed(() => workplace.value?.role === 'owner');
const subscription = computed(() => currentBusiness.value?.subscription ?? null);

// Staff: the areas this business opens for them, in the order of the list above.
const openAreas = computed(() => {
    const areas = currentBusiness.value?.areas ?? {};

    return Object.keys(AREA_LABELS)
        .filter((key) => areas[key] && areas[key] !== 'none')
        .map((key) => ({ key, label: AREA_LABELS[key], level: LEVEL_LABELS[areas[key]] }));
});

const roleText = computed(() => {
    const business = currentBusiness.value;
    if (business?.role === 'partner') {
        return 'Partner';
    }

    return business?.department_name ?? '';
});
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Welcome{{ firstName ? `, ${firstName}` : '' }}</h1>
            <div class="sub">
                {{ currentBusiness ? currentBusiness.name : 'Loading your business…' }}
                <template v-if="!isOwner && roleText"> · {{ roleText }}</template>
            </div>
        </div>
    </div>

    <DashboardPanel v-if="currentBusiness && can('reports', 'view')" :business-id="currentBusiness.business_id" :has-several-businesses="hasSeveralBusinesses" />

    <template v-if="currentBusiness && isOwner">
        <div v-if="subscription.status === 'awaiting_plan'" class="alert warn">
            <AppIcon name="gift" />
            <div class="grow">
                <b>{{ currentBusiness.name }} has no plan yet.</b> Start the free trial or choose a plan to begin billing.
            </div>
            <RouterLink
                class="btn primary sm"
                :to="{ path: '/onboarding', query: { step: 'plan', business: currentBusiness.business_id } }"
            >
                Choose plan
            </RouterLink>
        </div>
        <div v-else-if="subscription.status === 'expired'" class="alert bad">
            <AppIcon name="alert" />
            <div class="grow">
                <b>The plan ended on {{ formatDate(subscription.ends_at) }}.</b>
                The business is read-only until a plan is bought; your data stays.
            </div>
        </div>

        <div class="grid g3 mt">
            <div class="card">
                <div class="t-sub">Plan</div>
                <div class="t-main mt-s">{{ PLAN_LABELS[subscription.status] }}</div>
                <div v-if="subscription.ends_at" class="muted">
                    {{ subscription.days_left }} days left · until {{ formatDate(subscription.ends_at) }}
                </div>
            </div>
            <div class="card">
                <div class="t-sub">Business code</div>
                <div class="t-main mt-s mono">{{ currentBusiness.business_code }}</div>
                <div class="muted">The fixed id of this business.</div>
            </div>
            <div class="card">
                <div class="t-sub">Warehouses</div>
                <div class="t-main mt-s">{{ currentBusiness.warehouse_count }}</div>
                <div class="muted">{{ currentBusiness.business_type_label }}</div>
            </div>
        </div>
    </template>

    <div v-else-if="currentBusiness" class="grid g-side">
        <div class="card">
            <div class="card-head"><h2><AppIcon name="shield" /> What you can open here</h2></div>
            <div v-if="openAreas.length" class="list">
                <div v-for="area in openAreas" :key="area.key" class="list-item">
                    <div class="grow t-main">{{ area.label }}</div>
                    <span class="badge">{{ area.level }}</span>
                </div>
            </div>
            <p v-else class="muted">Nothing is open for you here yet. Ask the owner to give your department some access.</p>
        </div>
        <div class="stack">
            <div class="card">
                <h3>Money figures</h3>
                <p class="muted mt-s">
                    {{ currentBusiness.money
                        ? 'You can see cost, profit, dues and expenses.'
                        : 'Hidden for you: you work with quantities and selling prices.' }}
                </p>
            </div>
            <div class="card">
                <h3>Your work pages</h3>
                <p class="muted mt-s">Sales, stock and the other pages open here as each module goes live.</p>
            </div>
        </div>
    </div>
</template>
