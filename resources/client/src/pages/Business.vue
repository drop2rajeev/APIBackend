<script setup>
import { computed, inject, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import { businesses, formatDate, initialsOf, loadBusinesses, PLAN_LABELS } from '../businesses.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import CopyButton from '../components/CopyButton.vue';
import HistoryList from '../components/HistoryList.vue';

const TABS = [
    ['profile', 'Profile'],
    ['address', 'Address'],
    ['history', 'History'],
];

const ADDRESS_FIELDS = ['email', 'phone', 'address_line1', 'address_line2', 'city', 'state_code', 'pincode', 'country_id'];

const ADDRESS_PARTS = [
    ['billing', 'Billing address', 'Prints on invoices.'],
    ['delivery', 'Delivery address', 'Used for dispatch and e-way bills.'],
];

const route = useRoute();
const router = useRouter();
const { currentBusiness, isOwner, access, can } = inject('shell');

const details = ref(null);
const options = ref(null);
const error = ref('');
const notice = ref('');
const fieldErrors = ref({});
const isSaving = ref(false);
const logoInput = ref(null);

const profile = reactive({ name: '', business_type: '', gstin: '', phone: '', email: '' });
const address = reactive({ is_delivery_same_as_billing: true, billing: {}, delivery: {} });

// History is the owner's and the partners' (the API checks the same).
const canSeeHistory = computed(() => isOwner.value || access.value?.role === 'partner');
const tabs = computed(() => TABS.filter(([key]) => key !== 'history' || canSeeHistory.value));

const tab = computed(() => {
    const isKnown = tabs.value.some(([key]) => key === route.query.tab);

    return isKnown ? route.query.tab : 'profile';
});

const businessId = computed(() => currentBusiness.value?.business_id ?? null);

// Same rule as the API: "settings" view reads this page, edit changes it; the plan is the owner's (billing).
const canEdit = computed(() => can('settings', 'edit'));

const planBadge = computed(() => {
    const subscription = details.value?.subscription;
    if (!subscription) {
        return '';
    }

    const label = PLAN_LABELS[subscription.status];

    return subscription.ends_at ? `${label} · ${subscription.days_left} days` : label;
});

/** Blank text goes as null, so the API stores "not set" rather than "". */
function clean(value) {
    if (typeof value !== 'string') {
        return value;
    }

    const trimmed = value.trim();

    return trimmed === '' ? null : trimmed;
}

function fillForms(data) {
    details.value = data;

    Object.assign(profile, {
        name: data.name,
        business_type: data.business_type,
        gstin: data.gstin ?? '',
        phone: data.phone ?? '',
        email: data.email ?? '',
    });

    address.is_delivery_same_as_billing = data.address?.is_delivery_same_as_billing ?? true;

    for (const [part] of ADDRESS_PARTS) {
        const saved = data.address?.[part] ?? {};
        const emptyValue = (field) => (field === 'country_id' ? null : '');

        address[part] = Object.fromEntries(ADDRESS_FIELDS.map((field) => [field, saved[field] ?? emptyValue(field)]));
    }
}

function loadOptions() {
    if (options.value) {
        return null;
    }

    return authApi('/v1/client/businesses/options').then((json) => {
        options.value = json.data;
    });
}

// One GET per business opened; the type / state / country lists once per visit.
watch(businessId, async (id) => {
    if (!id) {
        return;
    }

    error.value = '';
    notice.value = '';
    fieldErrors.value = {};

    try {
        const [json] = await Promise.all([authApi(`/v1/client/businesses/${id}`), loadOptions()]);
        fillForms(json.data);
    } catch (failure) {
        error.value = failure.message;
    }
}, { immediate: true });

function openTab(key) {
    router.replace({ query: { ...route.query, tab: key } });
}

/** One save path for every form: errors under their fields, the business switcher refreshed after a change. */
async function save(path, request) {
    isSaving.value = true;
    error.value = '';
    notice.value = '';
    fieldErrors.value = {};

    try {
        const json = await authApi(`/v1/client/businesses/${businessId.value}${path}`, request);
        fillForms(json.data);
        notice.value = json.message;
        await refreshSwitcher(json.data);
    } catch (failure) {
        // Only a 422 carries field errors; any other message is shown as it is.
        const isFieldError = failure.status === 422 && failure.errors;
        error.value = isFieldError ? 'Please check the highlighted fields.' : failure.message;
        fieldErrors.value = isFieldError ? failure.errors : {};
    } finally {
        isSaving.value = false;
    }
}

/** The owner reloads the full list; anyone else has only the businesses of their access, so just the name is updated. */
async function refreshSwitcher(data) {
    if (isOwner.value) {
        await loadBusinesses(true);

        return;
    }

    const entry = (businesses.value ?? []).find((business) => business.business_id === data.business_id);
    if (entry) {
        entry.name = data.name;
    }
}

function saveProfile() {
    const body = Object.fromEntries(Object.entries(profile).map(([key, value]) => [key, clean(value)]));

    return save('', { method: 'PUT', body });
}

function saveAddress() {
    const body = { is_delivery_same_as_billing: address.is_delivery_same_as_billing };

    for (const [part] of ADDRESS_PARTS) {
        for (const field of ADDRESS_FIELDS) {
            body[`${part}_${field}`] = clean(address[part][field]);
        }
    }

    return save('/address', { method: 'PUT', body });
}

function uploadLogo(event) {
    const file = event.target.files?.[0];
    event.target.value = '';

    if (!file) {
        return;
    }

    const body = new FormData();
    body.append('logo', file);
    save('/logo', { method: 'POST', body });
}

/** The first error of an address field, e.g. billing + city → billing_city. */
function addressError(part, field) {
    return fieldErrors.value[`${part}_${field}`]?.[0] ?? null;
}
</script>

<template>
    <div class="page-head">
        <div>
            <div v-if="isOwner" class="crumbs">
                <RouterLink to="/businesses">Businesses</RouterLink> / {{ details?.name ?? '…' }}
            </div>
            <h1>
                {{ details?.name ?? 'Business' }}
                <span v-if="planBadge" class="badge">{{ planBadge }}</span>
            </h1>
            <div v-if="details" class="sub">
                {{ details.business_type_label }} · GSTIN {{ details.gstin ?? '—' }} · business #{{ details.business_id }}
            </div>
        </div>
        <div class="actions">
            <RouterLink class="btn" :to="{ path: '/', query: { business: businessId } }">
                <AppIcon name="home" />Open dashboard
            </RouterLink>
        </div>
    </div>

    <div class="tabs" role="tablist">
        <button
            v-for="[key, label] in tabs"
            :key="key"
            type="button"
            role="tab"
            :aria-selected="tab === key"
            :class="{ active: tab === key }"
            @click="openTab(key)"
        >
            {{ label }}
        </button>
    </div>

    <AppAlert :message="error" />
    <div v-if="notice" class="alert ok">
        <AppIcon name="check" />
        <div class="grow">{{ notice }}</div>
    </div>

    <section v-if="details && tab === 'profile'" class="grid g-side">
        <form class="card" novalidate @submit.prevent="saveProfile">
            <div class="card-head">
                <h2>Business profile</h2>
                <span v-if="!canEdit" class="badge">View only</span>
            </div>

            <fieldset class="bare" :disabled="!canEdit">
                <div class="form-grid">
                    <div class="field full">
                        <label>Business code <span class="badge">System generated</span></label>
                        <div class="input-group">
                            <input
                                class="mono"
                                :value="details.business_code"
                                readonly
                                disabled
                                style="flex: 1; min-width: 0; letter-spacing: .25em; font-weight: 700"
                            >
                            <CopyButton button-class="btn" :text="details.business_code" label="Copy" />
                        </div>
                        <div class="hint">The fixed id of this business. It never changes.</div>
                    </div>

                    <div :class="['field', { err: fieldErrors.name }]">
                        <label for="bz-name">Business name</label>
                        <input id="bz-name" v-model="profile.name" maxlength="150" required autocomplete="organization">
                        <div v-if="fieldErrors.name" class="hint">{{ fieldErrors.name[0] }}</div>
                    </div>

                    <div :class="['field', { err: fieldErrors.business_type }]">
                        <label for="bz-type">Type</label>
                        <select id="bz-type" v-model="profile.business_type">
                            <option v-for="type in options?.business_types ?? []" :key="type.value" :value="type.value">
                                {{ type.label }}
                            </option>
                        </select>
                        <div v-if="fieldErrors.business_type" class="hint">{{ fieldErrors.business_type[0] }}</div>
                    </div>

                    <div :class="['field', { err: fieldErrors.gstin }]">
                        <label for="bz-gstin">GSTIN <span class="faint">(optional)</span></label>
                        <input
                            id="bz-gstin"
                            v-model="profile.gstin"
                            class="mono"
                            maxlength="15"
                            style="text-transform: uppercase"
                        >
                        <div v-if="fieldErrors.gstin" class="hint">{{ fieldErrors.gstin[0] }}</div>
                    </div>

                    <div :class="['field', { err: fieldErrors.phone }]">
                        <label for="bz-phone">Phone <span class="faint">(optional)</span></label>
                        <input id="bz-phone" v-model="profile.phone" inputmode="tel" maxlength="16">
                        <div v-if="fieldErrors.phone" class="hint">{{ fieldErrors.phone[0] }}</div>
                    </div>

                    <div :class="['field', 'full', { err: fieldErrors.email }]">
                        <label for="bz-email">Email <span class="faint">(optional)</span></label>
                        <input id="bz-email" v-model="profile.email" type="email" maxlength="150">
                        <div v-if="fieldErrors.email" class="hint">{{ fieldErrors.email[0] }}</div>
                    </div>
                </div>
            </fieldset>

            <div v-if="canEdit" class="row mt" style="justify-content: flex-end">
                <button type="submit" class="btn primary" :disabled="isSaving">
                    <AppIcon name="check" />{{ isSaving ? 'Saving…' : 'Save changes' }}
                </button>
            </div>
        </form>

        <div class="stack">
            <div class="card">
                <h3>Logo</h3>
                <div class="row mt-s" style="flex-wrap: nowrap; align-items: flex-start">
                    <img v-if="details.logo_url" class="biz-logo lg" :src="details.logo_url" :alt="`${details.name} logo`">
                    <div v-else class="biz-logo lg">{{ initialsOf(details.name) }}</div>
                    <div>
                        <input ref="logoInput" type="file" accept="image/png,image/jpeg,image/webp" hidden @change="uploadLogo">
                        <button v-if="canEdit" type="button" class="btn sm" :disabled="isSaving" @click="logoInput.click()">
                            <AppIcon name="upload" />{{ details.logo_url ? 'Replace' : 'Upload' }}
                        </button>
                        <div v-if="fieldErrors.logo" class="hint down mt-s">{{ fieldErrors.logo[0] }}</div>
                        <div class="t-sub mt-s">PNG, JPG or WebP, max 1 MB. Shown next to the business name.</div>
                    </div>
                </div>
            </div>

            <div v-if="details.subscription" class="card">
                <h3>Plan</h3>
                <dl class="dl mt-s" style="grid-template-columns: 110px 1fr">
                    <dt>Status</dt>
                    <dd>{{ PLAN_LABELS[details.subscription.status] }}</dd>
                    <dt>Ends</dt>
                    <dd>{{ details.subscription.ends_at ? formatDate(details.subscription.ends_at) : '—' }}</dd>
                    <dt>Warehouses</dt>
                    <dd>{{ details.warehouse_count }}</dd>
                </dl>
            </div>
        </div>
    </section>

    <HistoryList v-else-if="tab === 'history' && businessId" :path="`/v1/client/businesses/${businessId}/history`" />

    <form v-else-if="details && tab === 'address'" novalidate @submit.prevent="saveAddress">
        <fieldset class="bare" :disabled="!canEdit">
            <label class="check mb">
                <input v-model="address.is_delivery_same_as_billing" type="checkbox"> Delivery address same as billing
            </label>

            <div class="grid g2">
                <template v-for="[part, title, hint] in ADDRESS_PARTS" :key="part">
                    <div v-if="part === 'billing' || !address.is_delivery_same_as_billing" class="card">
                        <div class="card-head">
                            <h2>{{ title }}</h2>
                            <span class="muted">{{ hint }}</span>
                        </div>

                        <div class="form-grid">
                            <div :class="['field', 'full', { err: addressError(part, 'address_line1') }]">
                                <label :for="`${part}-line1`">Address</label>
                                <input :id="`${part}-line1`" v-model="address[part].address_line1" maxlength="191">
                                <div v-if="addressError(part, 'address_line1')" class="hint">{{ addressError(part, 'address_line1') }}</div>
                            </div>

                            <div class="field full">
                                <label :for="`${part}-line2`">Address line 2 <span class="faint">(optional)</span></label>
                                <input :id="`${part}-line2`" v-model="address[part].address_line2" maxlength="191">
                            </div>

                            <div :class="['field', { err: addressError(part, 'city') }]">
                                <label :for="`${part}-city`">City</label>
                                <input :id="`${part}-city`" v-model="address[part].city" maxlength="100">
                                <div v-if="addressError(part, 'city')" class="hint">{{ addressError(part, 'city') }}</div>
                            </div>

                            <div :class="['field', { err: addressError(part, 'pincode') }]">
                                <label :for="`${part}-pincode`">Pincode</label>
                                <input :id="`${part}-pincode`" v-model="address[part].pincode" maxlength="10" inputmode="numeric">
                                <div v-if="addressError(part, 'pincode')" class="hint">{{ addressError(part, 'pincode') }}</div>
                            </div>

                            <div :class="['field', { err: addressError(part, 'state_code') }]">
                                <label :for="`${part}-state`">State</label>
                                <select :id="`${part}-state`" v-model="address[part].state_code">
                                    <option value="">Select state</option>
                                    <option v-for="state in options?.states ?? []" :key="state.state_code" :value="state.state_code">
                                        {{ state.name }} ({{ state.state_code }})
                                    </option>
                                </select>
                                <div v-if="addressError(part, 'state_code')" class="hint">{{ addressError(part, 'state_code') }}</div>
                            </div>

                            <div :class="['field', { err: addressError(part, 'country_id') }]">
                                <label :for="`${part}-country`">Country</label>
                                <select :id="`${part}-country`" v-model="address[part].country_id">
                                    <option :value="null">Select country</option>
                                    <option
                                        v-for="country in options?.countries ?? []"
                                        :key="country.country_id"
                                        :value="country.country_id"
                                    >
                                        {{ country.name }}
                                    </option>
                                </select>
                                <div v-if="addressError(part, 'country_id')" class="hint">{{ addressError(part, 'country_id') }}</div>
                            </div>

                            <div :class="['field', { err: addressError(part, 'phone') }]">
                                <label :for="`${part}-phone`">Contact phone <span class="faint">(optional)</span></label>
                                <input :id="`${part}-phone`" v-model="address[part].phone" inputmode="tel" maxlength="16">
                                <div v-if="addressError(part, 'phone')" class="hint">{{ addressError(part, 'phone') }}</div>
                            </div>

                            <div :class="['field', { err: addressError(part, 'email') }]">
                                <label :for="`${part}-email`">Contact email <span class="faint">(optional)</span></label>
                                <input :id="`${part}-email`" v-model="address[part].email" type="email" maxlength="150">
                                <div v-if="addressError(part, 'email')" class="hint">{{ addressError(part, 'email') }}</div>
                            </div>
                        </div>
                    </div>
                </template>
            </div>
        </fieldset>

        <div v-if="canEdit" class="row mt" style="justify-content: flex-end">
            <button type="submit" class="btn primary" :disabled="isSaving">
                <AppIcon name="check" />{{ isSaving ? 'Saving…' : 'Save address' }}
            </button>
        </div>
    </form>
</template>
