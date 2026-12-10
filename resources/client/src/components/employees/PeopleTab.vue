<script setup>
import { computed, inject, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { isWithin } from '../../access.js';
import { formatDate, initialsOf } from '../../businesses.js';
import AppIcon from '../AppIcon.vue';
import CopyButton from '../CopyButton.vue';
import AccessModal from './AccessModal.vue';

const STATUSES = [
    ['all', 'All'],
    ['active', 'Active'],
    ['invited', 'Invited'],
    ['disabled', 'Disabled'],
    ['removed', 'Removed'],
];

const route = useRoute();
const { person, currentBusiness } = inject('shell');
const {
    staff,
    setup,
    isBusy,
    businessId,
    isRemovedView,
    isOwner,
    canManage,
    accessLimit,
    send,
    setQuery,
    askConfirm,
} = inject('employeesPage');

const search = ref(String(route.query.q ?? ''));
const editing = ref(null);

const status = computed(() => {
    const isKnown = STATUSES.some(([key]) => key === route.query.status);

    return isKnown ? route.query.status : 'all';
});

// Status and search filter the loaded list in memory; only "Removed" asks the API for other rows.
const employees = computed(() => {
    const needle = search.value.trim().toLowerCase();

    return staff.value.employees.filter((employee) => {
        const isStatusMatch = isRemovedView.value || status.value === 'all' || employee.status === status.value;
        const isTextMatch = !needle || [employee.name, employee.email, employee.phone]
            .some((value) => value?.toLowerCase().includes(needle));

        return isStatusMatch && isTextMatch;
    });
});

const counts = computed(() => {
    const countOf = (key) => staff.value.employees.filter((employee) => employee.status === key).length;

    return { active: countOf('active'), invited: countOf('invited'), disabled: countOf('disabled') };
});

const owner = computed(() => staff.value.owner);
const showsOwner = computed(() => status.value === 'all' && owner.value && !search.value.trim());
const seats = computed(() => staff.value.seats);
const isFull = computed(() => seats.value.limit !== null && seats.value.used >= seats.value.limit);

watch(search, (value) => setQuery({ q: value.trim() }));

/** Same rule as the API: never a partner or one's own row unless owner, and only people within the manager's own access. */
function mayChange(employee) {
    if (isOwner.value) {
        return true;
    }

    const isOwnRow = employee.email === person.value?.email;
    if (!canManage.value || employee.role === 'partner' || isOwnRow) {
        return false;
    }

    return accessLimit.value === null || isWithin(employee.access, accessLimit.value);
}

function staffPath(suffix = '') {
    return `/v1/client/businesses/${businessId.value}/employees${suffix}`;
}

function pickStatus(key) {
    setQuery({ status: key === 'all' ? null : key });
}

function setStatus(employee, value) {
    send(staffPath(`/${employee.employee_id}/status`), { method: 'PATCH', body: { status: value } });
}

function toggleStatus(employee) {
    setStatus(employee, employee.status === 'active' ? 'disabled' : 'active');
}

function resend(employee) {
    send(staffPath(`/${employee.employee_id}/resend`), { method: 'POST' });
}

function restore(employee) {
    send(staffPath(`/${employee.employee_id}/restore`), { method: 'POST' });
}

function askRemove(employee) {
    const text = employee.status === 'invited'
        ? 'The invite stops working. You can restore it from Removed later.'
        : 'They lose access to this business at once. Their past work keeps their name; you can restore them from Removed.';

    askConfirm(`Remove ${employee.name ?? employee.email}?`, text, 'Remove', () => {
        return send(staffPath(`/${employee.employee_id}`), { method: 'DELETE' });
    });
}

/** [badge class, text] for the status column. */
function statusBadge(employee) {
    if (isRemovedView.value) {
        return ['', 'Removed'];
    }
    if (employee.status === 'invited' && employee.is_invite_expired) {
        return ['bad', 'Invite expired'];
    }
    if (employee.status === 'invited') {
        return ['info', `Invited · until ${formatDate(employee.invite_expires_at)}`];
    }

    return employee.status === 'active' ? ['ok', 'Active'] : ['', 'Disabled'];
}

function contactLine(employee) {
    if (!employee.name) {
        return 'Waiting for them to accept';
    }

    return [employee.email, employee.phone].filter(Boolean).join(' · ');
}
</script>

<template>
    <div v-if="canManage" class="row mb" style="justify-content: flex-end">
        <button type="button" class="btn primary" :disabled="!setup" @click="editing = { employee: null }">
            <AppIcon name="plus" />Invite employee
        </button>
    </div>

    <div class="grid g3">
        <div class="card kpi">
            <div class="label">People</div>
            <div class="value">{{ isRemovedView ? '—' : staff.employees.length }}</div>
            <div class="delta">{{ counts.active }} active · {{ counts.invited }} invited · {{ counts.disabled }} disabled</div>
        </div>

        <div class="card kpi">
            <div class="label">Seats (you included)</div>
            <div :class="['value', { down: isFull }]">{{ seats.used }} / {{ seats.limit ?? '∞' }}</div>
            <div class="delta">
                {{ seats.has_plan ? 'Disabled and removed people don’t count' : 'Start the trial or choose a plan to add staff' }}
            </div>
        </div>

        <div class="card kpi">
            <div class="label">Business code</div>
            <div class="row" style="flex-wrap: nowrap">
                <b class="value mono grow" style="letter-spacing: .15em">{{ currentBusiness.business_code }}</b>
                <CopyButton :text="currentBusiness.business_code" label="Copy" />
            </div>
            <div class="delta">The fixed id of this business; staff sign in with their own email.</div>
        </div>
    </div>

    <div class="card flush mt">
        <div class="toolbar">
            <div class="grow">
                <input v-model="search" type="search" placeholder="Name, email or mobile…" aria-label="Search people">
            </div>
            <div class="seg" role="radiogroup" aria-label="Status">
                <button
                    v-for="[key, label] in STATUSES"
                    :key="key"
                    type="button"
                    role="radio"
                    :aria-checked="status === key"
                    :class="{ active: status === key }"
                    @click="pickStatus(key)"
                >
                    {{ label }}
                </button>
            </div>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Person</th>
                        <th>Access</th>
                        <th>Status</th>
                        <th />
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="showsOwner">
                        <td>
                            <div class="row" style="flex-wrap: nowrap">
                                <span class="avatar">{{ initialsOf(owner.name) }}</span>
                                <div>
                                    <div class="t-main">
                                        {{ owner.name }}
                                        <span v-if="owner.email === person?.email" class="badge brand">You</span>
                                    </div>
                                    <div class="t-sub">{{ owner.email }}</div>
                                </div>
                            </div>
                        </td>
                        <td><span class="badge"><b>Owner</b> · every business</span></td>
                        <td><span class="badge ok">Active</span></td>
                        <td />
                    </tr>

                    <tr v-for="employee in employees" :key="employee.employee_id">
                        <td>
                            <div class="row" style="flex-wrap: nowrap">
                                <span :class="['avatar', { pending: !employee.name }]">
                                    {{ initialsOf(employee.name ?? employee.email) }}
                                </span>
                                <div>
                                    <div class="t-main">{{ employee.name ?? employee.email }}</div>
                                    <div class="t-sub">{{ contactLine(employee) }}</div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <span v-if="employee.role === 'partner'" class="badge brand">Partner</span>
                            <span v-else class="badge">{{ employee.department_name }}</span>
                            <span
                                v-if="employee.personal_permissions"
                                class="badge warn"
                                title="A few areas differ from the department"
                            >
                                custom
                            </span>
                        </td>
                        <td>
                            <span :class="['badge', statusBadge(employee)[0]]">{{ statusBadge(employee)[1] }}</span>
                        </td>
                        <td class="num">
                            <div v-if="mayChange(employee)" class="row" style="justify-content: flex-end; gap: 6px">
                                <button
                                    v-if="isRemovedView"
                                    type="button"
                                    class="btn sm"
                                    :disabled="isBusy"
                                    @click="restore(employee)"
                                >
                                    Restore
                                </button>

                                <template v-else>
                                    <button
                                        type="button"
                                        class="btn sm ghost"
                                        :disabled="isBusy || !setup"
                                        @click="editing = { employee }"
                                    >
                                        <AppIcon name="shield" />Access
                                    </button>
                                    <button
                                        v-if="employee.status === 'invited'"
                                        type="button"
                                        class="btn sm ghost"
                                        :disabled="isBusy"
                                        @click="resend(employee)"
                                    >
                                        <AppIcon name="send" />Resend
                                    </button>
                                    <button
                                        v-else
                                        type="button"
                                        class="btn sm ghost"
                                        :disabled="isBusy"
                                        @click="toggleStatus(employee)"
                                    >
                                        {{ employee.status === 'active' ? 'Disable' : 'Enable' }}
                                    </button>
                                    <button
                                        v-if="isOwner"
                                        type="button"
                                        class="btn sm ghost"
                                        :disabled="isBusy"
                                        @click="askRemove(employee)"
                                    >
                                        Remove
                                    </button>
                                </template>
                            </div>
                        </td>
                    </tr>

                    <tr v-if="!employees.length && !showsOwner">
                        <td colspan="4" class="muted">{{ isRemovedView ? 'Nobody removed.' : 'Nobody here yet.' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="pager">
            Invites count against the seats until they expire.
            <span class="badge warn">custom</span> = this person has a few areas different from their department.
        </div>
    </div>

    <AccessModal v-if="editing" :employee="editing.employee" @close="editing = null" />
</template>
