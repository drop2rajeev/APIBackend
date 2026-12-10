<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi, signOut } from '../api.js';
import { businesses, formatDate, loadBusinesses } from '../businesses.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import ThemeToggle from '../components/ThemeToggle.vue';

const STEPS = [
    ['business', '2 · Business details'],
    ['plan', '3 · Choose plan'],
    ['ready', '4 · Ready'],
];

const TYPE_ICONS = {
    general: 'grid',
    pharmacy: 'shield',
    electrical: 'zap',
    furniture: 'layers',
    cafe: 'cart',
    other: 'building',
};

const MONTH_CHOICES = [1, 3, 6, 12, 24, 48];

const CREATED_ITEMS = [
    ['building', 'Business', 'You are its owner'],
    ['layers', 'Warehouse “Main”', 'Rename or add more later'],
    ['key', 'Business code', 'The fixed id of this business'],
];

const route = useRoute();
const router = useRouter();

const person = ref(null);
const status = ref(null);
const options = ref(null);
const plans = ref(null);
const error = ref('');
const fieldErrors = ref({});
const isSaving = ref(false);

const form = reactive({
    business_type: 'general',
    name: '',
    gstin: '',
    phone: '',
    email: '',
    billing_address_line1: '',
    billing_address_line2: '',
    billing_city: '',
    billing_state_code: '',
    billing_pincode: '',
    billing_country_id: null,
});

const step = computed(() => route.query.step ?? status.value?.next_step ?? null);
const businessId = computed(() => Number(route.query.business ?? status.value?.plan_business_id) || null);
const business = computed(() => (businesses.value ?? []).find((each) => each.business_id === businessId.value) ?? null);
const months = computed(() => Number(route.query.months) || 12);
const paidPlans = computed(() => (plans.value?.plans ?? []).filter((plan) => plan.duration_count === months.value));
const hasBusinesses = computed(() => (businesses.value ?? []).length > 0);
const homeLink = computed(() => ({ path: '/', query: businessId.value ? { business: businessId.value } : {} }));

function formatMoney(value) {
    return `₹${Number(value).toLocaleString('en-IN', { maximumFractionDigits: 0 })}`;
}

function savingPercent(plan) {
    return plan.strike_price ? Math.round((1 - plan.price / plan.strike_price) * 100) : 0;
}

function goTo(query) {
    router.push({ query: { ...route.query, ...query } });
}

/** Blank text goes as null, so the API stores "not set" rather than "". */
function clean(value) {
    if (typeof value !== 'string') {
        return value;
    }

    const trimmed = value.trim();

    return trimmed === '' ? null : trimmed;
}

onMounted(async () => {
    authApi('/v1/auth/my-profile')
        .then((json) => (person.value = json.data))
        .catch(() => {});

    try {
        const [onboarding] = await Promise.all([authApi('/v1/client/onboarding'), loadBusinesses()]);
        status.value = onboarding.data;
    } catch (failure) {
        // A sign-in working in someone else's account sets up its own business from "Choose where to work".
        if (failure.status === 403) {
            router.replace('/workplace');

            return;
        }
        error.value = failure.message;

        return;
    }

    // No step in the URL: open the one the account is at, without adding a history entry.
    if (!route.query.step) {
        const query = { step: status.value.next_step };
        if (status.value.plan_business_id) {
            query.business = status.value.plan_business_id;
        }

        router.replace({ query });
    }
});

// Each step loads only what it shows, once.
watch(step, async (current) => {
    error.value = '';

    try {
        if (current === 'business' && !options.value) {
            options.value = (await authApi('/v1/client/businesses/options')).data;
            form.billing_country_id ??= options.value.countries[0]?.country_id ?? null;
        }

        if (current === 'plan' && !plans.value) {
            plans.value = (await authApi('/v1/client/plans')).data;
        }
    } catch (failure) {
        error.value = failure.message;
    }
}, { immediate: true });

// A valid GSTIN starts with the state code: pick that state for the owner.
watch(() => form.gstin, (gstin) => {
    const code = gstin.trim().slice(0, 2);
    const isKnownState = options.value?.states.some((state) => state.state_code === code);

    if (/^\d{2}$/.test(code) && isKnownState) {
        form.billing_state_code = code;
    }
});

async function createBusiness() {
    isSaving.value = true;
    error.value = '';
    fieldErrors.value = {};

    try {
        const body = Object.fromEntries(Object.entries(form).map(([key, value]) => [key, clean(value)]));

        const json = await authApi('/v1/client/businesses', {
            method: 'POST',
            body: { ...body, gstin: body.gstin?.toUpperCase() ?? null, is_delivery_same_as_billing: true },
        });

        await loadBusinesses(true);
        router.push({ query: { step: 'plan', business: json.data.business_id } });
    } catch (failure) {
        // Only a 422 carries field errors; any other message is shown as it is.
        const isFieldError = failure.status === 422 && failure.errors;
        error.value = isFieldError ? 'Please check the highlighted fields.' : failure.message;
        fieldErrors.value = isFieldError ? failure.errors : {};
    } finally {
        isSaving.value = false;
    }
}

async function startTrial() {
    isSaving.value = true;
    error.value = '';

    try {
        await authApi(`/v1/client/businesses/${businessId.value}/trial`, { method: 'POST' });
        await loadBusinesses(true);
        router.push({ query: { step: 'ready', business: businessId.value } });
    } catch (failure) {
        error.value = failure.message;
    } finally {
        isSaving.value = false;
    }
}

function signOutHere() {
    signOut().catch(() => {});
}
</script>

<template>
    <div class="wiz">
        <div class="wiz-top">
            <div class="brand" style="padding: 0"><div class="brand-mark">B</div>BizDesk</div>
            <span class="muted hide-sm">· Set up your business</span>
            <span class="row" style="margin-left: auto">
                <RouterLink v-if="hasBusinesses" class="btn sm ghost" :to="homeLink">
                    <AppIcon name="home" />Dashboard
                </RouterLink>
                <ThemeToggle />
                <span class="muted hide-sm">{{ person?.email }}</span>
                <button type="button" class="btn sm ghost" title="Sign out" aria-label="Sign out" @click="signOutHere">
                    <AppIcon name="logout" />
                </button>
            </span>
        </div>

        <div class="steps">
            <div class="done"><AppIcon name="check" /> 1 · Account verified</div>
            <div v-for="[key, label] in STEPS" :key="key" :class="{ active: step === key }">{{ label }}</div>
        </div>

        <AppAlert :message="error" />

        <section v-if="step === 'business'">
            <form class="grid g-side" novalidate @submit.prevent="createBusiness">
                <div class="card">
                    <div class="card-head">
                        <h2><AppIcon name="building" /> Tell us about your business</h2>
                    </div>

                    <label>Business type</label>
                    <div class="grid g3 mb type-grid">
                        <button
                            v-for="type in options?.business_types ?? []"
                            :key="type.value"
                            type="button"
                            :class="['card', 'type-card', { selected: form.business_type === type.value }]"
                            @click="form.business_type = type.value"
                        >
                            <AppIcon :name="TYPE_ICONS[type.value] ?? 'building'" />
                            <div class="t-main mt-s">{{ type.label }}</div>
                        </button>
                    </div>

                    <div class="form-grid">
                        <div :class="['field', 'full', { err: fieldErrors.name }]">
                            <label for="ob-name">Business name</label>
                            <input id="ob-name" v-model="form.name" maxlength="150" required autocomplete="organization">
                            <div v-if="fieldErrors.name" class="hint">{{ fieldErrors.name[0] }}</div>
                        </div>

                        <div :class="['field', { err: fieldErrors.gstin }]">
                            <label for="ob-gstin">GSTIN <span class="faint">(optional)</span></label>
                            <input id="ob-gstin" v-model="form.gstin" class="mono" maxlength="15" style="text-transform: uppercase">
                            <div class="hint">{{ fieldErrors.gstin?.[0] ?? 'Its first two digits pick the state.' }}</div>
                        </div>

                        <div :class="['field', { err: fieldErrors.phone }]">
                            <label for="ob-phone">Business phone <span class="faint">(optional)</span></label>
                            <input id="ob-phone" v-model="form.phone" inputmode="tel" maxlength="16">
                            <div class="hint">{{ fieldErrors.phone?.[0] ?? 'Blank = your own phone.' }}</div>
                        </div>

                        <div :class="['field', 'full', { err: fieldErrors.email }]">
                            <label for="ob-email">Business email <span class="faint">(optional)</span></label>
                            <input id="ob-email" v-model="form.email" type="email" maxlength="150">
                            <div class="hint">{{ fieldErrors.email?.[0] ?? 'Blank = your own email.' }}</div>
                        </div>

                        <div :class="['field', 'full', { err: fieldErrors.billing_address_line1 }]">
                            <label for="ob-line1">Address</label>
                            <input
                                id="ob-line1"
                                v-model="form.billing_address_line1"
                                maxlength="191"
                                required
                                autocomplete="address-line1"
                            >
                            <div v-if="fieldErrors.billing_address_line1" class="hint">{{ fieldErrors.billing_address_line1[0] }}</div>
                        </div>

                        <div class="field full">
                            <label for="ob-line2">Address line 2 <span class="faint">(optional)</span></label>
                            <input id="ob-line2" v-model="form.billing_address_line2" maxlength="191" autocomplete="address-line2">
                        </div>

                        <div :class="['field', { err: fieldErrors.billing_city }]">
                            <label for="ob-city">City</label>
                            <input id="ob-city" v-model="form.billing_city" maxlength="100" required autocomplete="address-level2">
                            <div v-if="fieldErrors.billing_city" class="hint">{{ fieldErrors.billing_city[0] }}</div>
                        </div>

                        <div :class="['field', { err: fieldErrors.billing_pincode }]">
                            <label for="ob-pincode">Pincode</label>
                            <input
                                id="ob-pincode"
                                v-model="form.billing_pincode"
                                maxlength="10"
                                inputmode="numeric"
                                autocomplete="postal-code"
                            >
                            <div v-if="fieldErrors.billing_pincode" class="hint">{{ fieldErrors.billing_pincode[0] }}</div>
                        </div>

                        <div :class="['field', { err: fieldErrors.billing_state_code }]">
                            <label for="ob-state">State</label>
                            <select id="ob-state" v-model="form.billing_state_code">
                                <option value="">Select state</option>
                                <option v-for="state in options?.states ?? []" :key="state.state_code" :value="state.state_code">
                                    {{ state.name }} ({{ state.state_code }})
                                </option>
                            </select>
                            <div v-if="fieldErrors.billing_state_code" class="hint">{{ fieldErrors.billing_state_code[0] }}</div>
                        </div>

                        <div :class="['field', { err: fieldErrors.billing_country_id }]">
                            <label for="ob-country">Country</label>
                            <select id="ob-country" v-model="form.billing_country_id">
                                <option v-for="country in options?.countries ?? []" :key="country.country_id" :value="country.country_id">
                                    {{ country.name }}
                                </option>
                            </select>
                            <div v-if="fieldErrors.billing_country_id" class="hint">{{ fieldErrors.billing_country_id[0] }}</div>
                        </div>
                    </div>

                    <div class="row between mt">
                        <span class="faint">Delivery address, logo and more can be added later.</span>
                        <button type="submit" class="btn primary" :disabled="isSaving || !options">
                            <AppIcon name="arrow" />{{ isSaving ? 'Saving…' : 'Continue' }}
                        </button>
                    </div>
                </div>

                <div class="stack">
                    <div class="card">
                        <h3>What gets created</h3>
                        <div class="list mt-s">
                            <div v-for="[icon, title, text] in CREATED_ITEMS" :key="title" class="list-item">
                                <AppIcon :name="icon" />
                                <div class="grow">
                                    <div class="t-main">{{ title }}</div>
                                    <div class="t-sub">{{ text }}</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        </section>

        <section v-else-if="step === 'plan'">
            <div class="row between mb">
                <div>
                    <h2>Choose a plan{{ business ? ` for ${business.name}` : '' }}</h2>
                    <div class="muted">
                        Prices exclude 18% GST.
                        <template v-if="plans?.trial">Your account gets {{ plans.trial.duration_count }} days free, once.</template>
                    </div>
                </div>
                <div class="seg">
                    <button
                        v-for="count in MONTH_CHOICES"
                        :key="count"
                        type="button"
                        :class="{ active: months === count }"
                        @click="goTo({ months: count })"
                    >
                        {{ count }} mo
                    </button>
                </div>
            </div>

            <div class="grid g4">
                <div v-if="plans?.trial" class="card plan selected">
                    <span class="ribbon badge ok">Recommended</span>
                    <div class="t-main">Free trial</div>
                    <div class="price">₹0</div>
                    <div class="muted">{{ plans.trial.duration_count }} days · then pick a plan</div>
                    <ul>
                        <li>{{ plans.trial.max_users ?? 'Unlimited' }} users</li>
                        <li>{{ plans.trial.max_warehouses ?? 'Unlimited' }} warehouses</li>
                        <li>No card required</li>
                    </ul>
                </div>

                <div v-for="plan in paidPlans" :key="plan.plan_id" class="card plan">
                    <div class="t-main">{{ plan.plan_name }}</div>
                    <div class="price">
                        {{ formatMoney(plan.price) }}
                        <span v-if="plan.strike_price" class="strike">{{ formatMoney(plan.strike_price) }}</span>
                    </div>
                    <div class="muted">
                        {{ formatMoney(plan.price_per_month) }} / month
                        <template v-if="savingPercent(plan)">· save {{ savingPercent(plan) }}%</template>
                    </div>
                    <ul>
                        <li>{{ plan.max_users ?? 'Unlimited' }} users</li>
                        <li>{{ plan.max_warehouses ?? 'Unlimited' }} warehouses</li>
                    </ul>
                </div>
            </div>

            <div v-if="plans?.trial" class="alert ok mt">
                <AppIcon name="gift" />
                <div class="grow">
                    <b>Start with the free trial.</b> Nothing to pay today. Online payment for the plans above is coming soon.
                </div>
            </div>
            <div v-else-if="plans" class="alert info mt">
                <AppIcon name="clock" />
                <div class="grow">Your free trial has been used. Online payment for the plans above is coming soon.</div>
            </div>

            <div class="row between">
                <RouterLink class="btn" :to="homeLink">Skip for now</RouterLink>
                <button
                    v-if="plans?.trial"
                    type="button"
                    class="btn primary"
                    :disabled="isSaving || !businessId"
                    @click="startTrial"
                >
                    <AppIcon name="check" />{{ isSaving ? 'Starting…' : 'Start free trial' }}
                </button>
            </div>
        </section>

        <section v-else-if="step === 'ready'">
            <div class="card" style="text-align: center; padding: 40px">
                <div class="ready-orb"><AppIcon name="zap" /></div>
                <h1>{{ business?.name ?? 'Your business' }} is ready</h1>
                <p v-if="business?.subscription.ends_at" class="muted">
                    {{ business.subscription.status === 'trial' ? 'Trial' : 'Plan' }} active until
                    <b style="color: var(--text)">{{ formatDate(business.subscription.ends_at) }}</b>
                    · business code <b class="mono" style="color: var(--text)">{{ business.business_code }}</b>
                </p>
                <RouterLink class="btn primary lg mt" :to="homeLink">
                    <AppIcon name="home" />Open dashboard
                </RouterLink>
            </div>
        </section>
    </div>
</template>
