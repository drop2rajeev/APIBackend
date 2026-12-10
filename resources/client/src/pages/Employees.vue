<script setup>
import { computed, inject, onMounted, provide, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import ConfirmModal from '../components/ConfirmModal.vue';
import DepartmentsTab from '../components/employees/DepartmentsTab.vue';
import HistoryList from '../components/HistoryList.vue';
import PeopleTab from '../components/employees/PeopleTab.vue';

const TABS = [
    ['people', 'People'],
    ['departments', 'Departments'],
    ['history', 'History'],
];

const HISTORY_LOGS = [
    ['staff', 'Staff'],
    ['departments', 'Departments'],
];

const route = useRoute();
const router = useRouter();
const { currentBusiness, isOwner, access, can } = inject('shell');

const staff = ref(null);
const setup = ref(null);
const error = ref('');
const notice = ref('');
const fieldErrors = ref({});
const isBusy = ref(false);
const confirming = ref(null);

// History is the owner's and the partners' (the API checks the same).
const canSeeHistory = computed(() => isOwner.value || access.value?.role === 'partner');
const tabs = computed(() => TABS.filter(([key]) => key !== 'history' || canSeeHistory.value));

const tab = computed(() => {
    const isKnown = tabs.value.some(([key]) => key === route.query.tab);

    return isKnown ? route.query.tab : 'people';
});

const historyLog = computed(() => (route.query.log === 'departments' ? 'departments' : 'staff'));

const historyPath = computed(() => {
    if (historyLog.value === 'departments') {
        return '/v1/client/departments/history';
    }

    return `/v1/client/businesses/${businessId.value}/employees/history`;
});

const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const isRemovedView = computed(() => route.query.status === 'removed');
const liveDepartments = computed(() => (setup.value?.departments ?? []).filter((department) => !department.is_deleted));

// Same rules as the API: staff "edit" invites and changes people; partners, removals and departments stay with the owner.
const canManage = computed(() => can('staff', 'edit'));
// An employee manager gives only what they hold; the owner and partners hold everything.
const accessLimit = computed(() => (access.value?.role === 'employee' ? access.value : null));

/** Changes only the given query keys; empty values leave the URL. */
function setQuery(patch) {
    const query = { ...route.query, ...patch };

    for (const key of Object.keys(query)) {
        if (query[key] === '' || query[key] === null || query[key] === undefined) {
            delete query[key];
        }
    }

    router.replace({ query });
}

async function loadStaff() {
    if (!businessId.value) {
        return;
    }

    const removed = isRemovedView.value ? '?removed=1' : '';

    try {
        const json = await authApi(`/v1/client/businesses/${businessId.value}/employees${removed}`);
        staff.value = json.data;
    } catch (failure) {
        error.value = failure.message;
    }
}

async function loadDepartments() {
    try {
        const json = await authApi('/v1/client/departments');
        setup.value = json.data;
    } catch (failure) {
        error.value = failure.message;
    }
}

/** One path for every change: the answer replaces the list it belongs to, errors land under their fields. */
async function send(path, request, target = 'staff') {
    isBusy.value = true;
    error.value = '';
    notice.value = '';
    fieldErrors.value = {};

    try {
        const json = await authApi(path, request);

        if (target === 'staff') {
            staff.value = json.data;
        } else {
            setup.value = json.data;
        }
        notice.value = json.message;

        return true;
    } catch (failure) {
        // Only a 422 carries field errors; a 409 / 429 message is shown as it is.
        const isFieldError = failure.status === 422 && failure.errors;
        error.value = isFieldError ? 'Please check the highlighted fields.' : failure.message;
        fieldErrors.value = isFieldError ? failure.errors : {};

        return false;
    } finally {
        isBusy.value = false;
    }
}

/** Opens the confirm box; run is called when the person confirms. */
function askConfirm(title, text, action, run) {
    confirming.value = { title, text, action, run };
}

async function runConfirmed() {
    await confirming.value.run();
    confirming.value = null;
}

function clearMessages() {
    error.value = '';
    notice.value = '';
    fieldErrors.value = {};
}

function tabCount(key) {
    if (key === 'departments') {
        return liveDepartments.value.length;
    }

    return isRemovedView.value || !staff.value ? '·' : staff.value.employees.length;
}

provide('employeesPage', {
    staff,
    setup,
    error,
    fieldErrors,
    isBusy,
    businessId,
    isRemovedView,
    liveDepartments,
    isOwner,
    canManage,
    accessLimit,
    send,
    setQuery,
    askConfirm,
    loadStaff,
    clearMessages,
});

watch([businessId, isRemovedView], loadStaff, { immediate: true });
onMounted(loadDepartments);

// People counts change with every invite or removal, so the Departments tab reads them fresh.
watch(tab, (current) => {
    clearMessages();

    if (current === 'departments') {
        loadDepartments();
    }
});
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Employees</h1>
            <div class="sub">
                {{ currentBusiness?.name ?? '…' }} · partners and employees, each in a department{{ isOwner ? ' you can change per person' : '' }}
            </div>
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
            @click="setQuery({ tab: key })"
        >
            {{ label }}<span v-if="key !== 'history'" class="count">{{ tabCount(key) }}</span>
        </button>
    </div>

    <AppAlert :message="error" />
    <div v-if="notice" class="alert ok">
        <AppIcon name="check" />
        <div class="grow">{{ notice }}</div>
    </div>

    <PeopleTab v-if="tab === 'people' && staff" />
    <DepartmentsTab v-else-if="tab === 'departments' && setup" />
    <template v-else-if="tab === 'history' && businessId">
        <div class="seg mb">
            <button
                v-for="[key, label] in HISTORY_LOGS"
                :key="key"
                type="button"
                :class="{ active: historyLog === key }"
                @click="setQuery({ log: key, action: undefined })"
            >
                {{ label }}
            </button>
        </div>
        <HistoryList :path="historyPath" />
    </template>

    <ConfirmModal
        v-if="confirming"
        :title="confirming.title"
        :text="confirming.text"
        :action="confirming.action"
        :is-busy="isBusy"
        @confirm="runConfirmed"
        @cancel="confirming = null"
    />
</template>
