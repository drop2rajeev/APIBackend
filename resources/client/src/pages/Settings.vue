<script setup>
import { computed, inject, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import HistoryList from '../components/HistoryList.vue';
import IntegrationsPanel from '../components/IntegrationsPanel.vue';

const TABS = [
    ['profile', 'Profile'],
    ['company', 'Company'],
    ['integrations', 'Integrations'],
];

const MONTHS = Array.from({ length: 12 }, (_, index) => {
    return new Date(2000, index, 1).toLocaleDateString(undefined, { month: 'long' });
});

const route = useRoute();
const router = useRouter();
const { person, workplace } = inject('shell');

const settings = ref(null);
const error = ref('');
const notice = ref('');
const fieldErrors = ref({});
const isSaving = ref(false);
const profile = reactive({ name: '', phone: '' });
const company = reactive({ fy_start_month: 4 });

const tab = computed(() => {
    const isKnown = TABS.some(([key]) => key === route.query.tab);

    return isKnown ? route.query.tab : 'profile';
});

// Only the account owner changes the company settings; the API refuses anyone else.
const canChangeCompany = computed(() => settings.value?.company?.is_owner === true);
// The owner and partners see who changed the company settings (the API checks the same).
const canSeeHistory = computed(() => ['owner', 'partner'].includes(workplace.value?.role));
const isFyLocked = computed(() => !settings.value?.company?.can_change_fy || !canChangeCompany.value);

const currencyText = computed(() => {
    const currency = settings.value?.company?.currency;

    return currency ? `${currency.currency_code} — ${currency.name} (${currency.symbol})` : '—';
});

const fyHint = computed(() => {
    if (fieldErrors.value.fy_start_month) {
        return fieldErrors.value.fy_start_month[0];
    }

    return settings.value.company.can_change_fy
        ? 'Document numbers restart every financial year. Locked once the first numbered document is issued.'
        : 'Locked because numbered documents exist.';
});

/** "1 April – 31 March": the year ends the day before the start month comes round again. */
function fyLabel(month) {
    const lastDay = new Date(2001, month - 1, 0).getDate();
    const endMonth = MONTHS[(month + 10) % 12];

    return `1 ${MONTHS[month - 1]} – ${lastDay} ${endMonth}`;
}

function fillForms(data) {
    settings.value = data;
    Object.assign(profile, { name: data.profile.name, phone: data.profile.phone ?? '' });
    company.fy_start_month = data.company?.fy_start_month ?? 4;
}

onMounted(async () => {
    try {
        const json = await authApi('/v1/client/settings');
        fillForms(json.data);
    } catch (failure) {
        error.value = failure.message;
    }
});

function openTab(key) {
    notice.value = '';
    error.value = '';
    fieldErrors.value = {};
    router.replace({ query: { ...route.query, tab: key } });
}

async function save(path, body) {
    isSaving.value = true;
    error.value = '';
    notice.value = '';
    fieldErrors.value = {};

    try {
        const json = await authApi(`/v1/client/settings/${path}`, { method: 'PUT', body });
        fillForms(json.data);
        notice.value = json.message;

        // The profile menu shows the new name without another request.
        if (person.value) {
            person.value = { ...person.value, name: json.data.profile.name, phone: json.data.profile.phone };
        }
    } catch (failure) {
        // Only a 422 carries field errors; any other message is shown as it is.
        const isFieldError = failure.status === 422 && failure.errors;
        error.value = isFieldError ? 'Please check the highlighted fields.' : failure.message;
        fieldErrors.value = isFieldError ? failure.errors : {};
    } finally {
        isSaving.value = false;
    }
}

function saveProfile() {
    const phone = profile.phone.trim();

    return save('profile', { name: profile.name.trim(), phone: phone === '' ? null : phone });
}

function saveCompany() {
    return save('company', { fy_start_month: company.fy_start_month });
}
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Settings</h1>
            <div class="sub">Your own profile, and the company settings that apply to every business of this account.</div>
        </div>
    </div>

    <div class="tabs" role="tablist">
        <button
            v-for="[key, label] in TABS"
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

    <form
        v-if="settings && tab === 'profile'"
        class="card"
        style="max-width: 760px"
        novalidate
        @submit.prevent="saveProfile"
    >
        <div class="card-head"><h2>My profile</h2></div>

        <div class="form-grid">
            <div :class="['field', { err: fieldErrors.name }]">
                <label for="st-name">Full name</label>
                <input id="st-name" v-model="profile.name" maxlength="100" required autocomplete="name">
                <div v-if="fieldErrors.name" class="hint">{{ fieldErrors.name[0] }}</div>
            </div>

            <div :class="['field', { err: fieldErrors.phone }]">
                <label for="st-phone">Mobile <span class="faint">(optional)</span></label>
                <input id="st-phone" v-model="profile.phone" inputmode="tel" maxlength="16" autocomplete="tel">
                <div v-if="fieldErrors.phone" class="hint">{{ fieldErrors.phone[0] }}</div>
            </div>

            <div class="field full">
                <label for="st-email">Email (sign-in)</label>
                <div class="row" style="flex-wrap: nowrap">
                    <input id="st-email" :value="settings.profile.email" readonly disabled style="flex: 1">
                    <span class="badge ok"><AppIcon name="check" />Verified</span>
                </div>
            </div>
        </div>

        <div class="row mt" style="justify-content: flex-end">
            <button type="submit" class="btn primary" :disabled="isSaving">
                <AppIcon name="check" />{{ isSaving ? 'Saving…' : 'Save profile' }}
            </button>
        </div>
    </form>

    <template v-else-if="settings && tab === 'company'">
        <div v-if="!settings.company" class="alert info">
            <AppIcon name="building" />
            <div class="grow">Add your first business to set up the company settings.</div>
            <RouterLink class="btn sm primary" to="/onboarding?step=business">Add business</RouterLink>
        </div>

        <form v-else class="card" style="max-width: 760px" novalidate @submit.prevent="saveCompany">
            <div class="card-head">
                <h2>Company</h2>
                <span class="muted">applies to every business of this account</span>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="st-currency">Currency</label>
                    <div class="input-group">
                        <input id="st-currency" :value="currencyText" readonly style="flex: 1; min-width: 0">
                        <span class="addon"><AppIcon name="lock" /></span>
                    </div>
                    <div class="hint">Every amount of your company is in this currency.</div>
                </div>

                <div :class="['field', { err: fieldErrors.fy_start_month }]">
                    <label for="st-fy">Financial year</label>
                    <select id="st-fy" v-model.number="company.fy_start_month" :disabled="isFyLocked">
                        <option v-for="month in 12" :key="month" :value="month">
                            {{ fyLabel(month) }}{{ month === 4 ? ' (default)' : '' }}
                        </option>
                    </select>
                    <div class="hint">{{ fyHint }}</div>
                </div>
            </div>

            <div v-if="!canChangeCompany" class="t-sub mt">Only the account owner changes the company settings.</div>
            <div v-else class="row mt" style="justify-content: flex-end">
                <button type="submit" class="btn primary" :disabled="isSaving || !settings.company.can_change_fy">
                    <AppIcon name="check" />{{ isSaving ? 'Saving…' : 'Save company' }}
                </button>
            </div>
        </form>

        <div v-if="settings.company && canSeeHistory" class="mt" style="max-width: 760px">
            <HistoryList path="/v1/client/settings/company/history" />
        </div>
    </template>

    <template v-else-if="settings && tab === 'integrations'">
        <IntegrationsPanel v-if="canChangeCompany" />
        <div v-else class="alert info"><AppIcon name="lock" /><div class="grow">Only the account owner connects payment and message accounts.</div></div>
    </template>
</template>
