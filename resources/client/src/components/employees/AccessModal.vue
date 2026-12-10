<script setup>
import { computed, inject, onMounted, reactive } from 'vue';
import { copyPermissions, isWithin } from '../../access.js';
import AccessGrid from '../AccessGrid.vue';
import AppAlert from '../AppAlert.vue';
import AppIcon from '../AppIcon.vue';

// Invite (employee null) or change the access of one person.
const props = defineProps({
    employee: { type: Object, default: null },
});

const emit = defineEmits(['close']);

const { currentBusiness } = inject('shell');
const {
    setup,
    error,
    fieldErrors,
    isBusy,
    businessId,
    liveDepartments,
    isOwner,
    accessLimit,
    send,
    clearMessages,
} = inject('employeesPage');

/** A department above the manager's own access can't be given (the API refuses it too). */
function isAboveLimit(department) {
    return accessLimit.value !== null && !isWithin(department.permissions, accessLimit.value);
}

const form = reactive({
    email: '',
    choice: null,
    access: null,
});

const isInvite = computed(() => props.employee === null);

const chosenDepartment = computed(() => {
    if (form.choice === 'partner') {
        return null;
    }

    return departmentOf(form.choice);
});

const title = computed(() => {
    if (isInvite.value) {
        return 'Invite employee';
    }

    return `Access of ${props.employee.name ?? props.employee.email}`;
});

const emailHint = computed(() => {
    if (fieldErrors.value.email) {
        return fieldErrors.value.email[0];
    }

    return isInvite.value
        ? 'An invite link is emailed; access starts when they accept (valid 7 days).'
        : 'Fixed: to change it, remove this person and invite the new email.';
});

const departmentHint = computed(() => {
    if (fieldErrors.value.department_id) {
        return fieldErrors.value.department_id[0];
    }

    return form.choice === 'partner'
        ? 'Runs this business like you, minus billing, partners, deleting and keys.'
        : 'You can change single areas for this person below.';
});

function departmentOf(id) {
    return setup.value.departments.find((department) => department.department_id === id) ?? null;
}

// Picking another department starts from its access again.
function pickChoice() {
    form.access = form.choice === 'partner' ? null : copyPermissions(departmentOf(form.choice).permissions);
}

/** Only the areas (and money) that differ from the department are sent; none = exactly the department. */
function personalChanges() {
    const base = chosenDepartment.value.permissions;
    const changes = {};

    const changedAreas = Object.fromEntries(
        Object.entries(form.access.areas).filter(([area, level]) => base.areas[area] !== level),
    );
    if (Object.keys(changedAreas).length) {
        changes.areas = changedAreas;
    }
    if (form.access.money !== base.money) {
        changes.money = form.access.money;
    }

    return Object.keys(changes).length ? changes : null;
}

async function save() {
    const body = form.choice === 'partner'
        ? { role: 'partner' }
        : { role: 'employee', department_id: form.choice, permissions: personalChanges() };

    const path = `/v1/client/businesses/${businessId.value}/employees`;
    const isDone = isInvite.value
        ? await send(path, { method: 'POST', body: { ...body, email: form.email.trim() } })
        : await send(`${path}/${props.employee.employee_id}`, { method: 'PUT', body });

    if (isDone) {
        emit('close');
    }
}

onMounted(() => {
    clearMessages();

    if (isInvite.value) {
        const first = liveDepartments.value.find((department) => !isAboveLimit(department));
        form.choice = first?.department_id ?? (isOwner.value ? 'partner' : null);
        if (form.choice === null) {
            return;
        }
        pickChoice();

        return;
    }

    const employee = props.employee;
    form.email = employee.email;
    form.choice = employee.role === 'partner' ? 'partner' : employee.department_id;
    form.access = employee.access ? copyPermissions(employee.access) : null;
});
</script>

<template>
    <div class="modal-back" @click.self="emit('close')">
        <form
            class="modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="access-title"
            style="width: min(720px, 100%)"
            novalidate
            @submit.prevent="save"
        >
            <div class="row between mb">
                <h2 id="access-title">
                    <AppIcon :name="isInvite ? 'send' : 'shield'" /> {{ title }}
                </h2>
                <button type="button" class="btn sm ghost" aria-label="Close" @click="emit('close')">✕</button>
            </div>

            <AppAlert :message="error" />

            <div class="form-grid">
                <div :class="['field', { err: fieldErrors.email }]">
                    <label for="invite-email">Email</label>
                    <input
                        id="invite-email"
                        v-model="form.email"
                        type="email"
                        maxlength="150"
                        autocomplete="off"
                        required
                        :disabled="!isInvite"
                    >
                    <div class="hint">{{ emailHint }}</div>
                </div>

                <div :class="['field', { err: fieldErrors.department_id }]">
                    <label for="invite-role">Department</label>
                    <select id="invite-role" v-model="form.choice" @change="pickChoice">
                        <option
                            v-for="department in liveDepartments"
                            :key="department.department_id"
                            :value="department.department_id"
                            :disabled="isAboveLimit(department)"
                        >
                            {{ department.name }}{{ isAboveLimit(department) ? ' (more than your access)' : '' }}
                        </option>
                        <option v-if="isOwner" value="partner">Partner (owner-level, sees money)</option>
                    </select>
                    <div class="hint">{{ departmentHint }}</div>
                </div>
            </div>

            <details v-if="chosenDepartment && form.access" class="mt-s" :open="!!employee?.personal_permissions">
                <summary>Customise for this person</summary>
                <div class="row between mb">
                    <div class="t-sub">Starts from {{ chosenDepartment.name }}; changed rows are marked.</div>
                    <button type="button" class="btn sm ghost" @click="pickChoice">Reset to department</button>
                </div>
                <AccessGrid
                    v-model="form.access"
                    :areas="setup.areas"
                    :levels="setup.levels"
                    :base="chosenDepartment.permissions"
                    :limit="accessLimit"
                />
            </details>

            <div v-if="isInvite" class="money-row row between mt">
                <div>
                    <div class="t-sub">How they join</div>
                    <div>They get an email, sign in with their own email + password and accept the invite.</div>
                </div>
            </div>

            <div class="row mt" style="justify-content: flex-end">
                <button type="button" class="btn" @click="emit('close')">Cancel</button>
                <button type="submit" class="btn primary" :disabled="isBusy">
                    <AppIcon :name="isInvite ? 'send' : 'check'" />
                    {{ isBusy ? 'Saving…' : (isInvite ? 'Send invite' : 'Save access') }}
                </button>
            </div>
        </form>
    </div>
</template>
