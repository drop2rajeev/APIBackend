<script setup>
import { computed, inject, reactive, watch } from 'vue';
import { useRoute } from 'vue-router';
import { blankPermissions, copyPermissions } from '../../access.js';
import AccessGrid from '../AccessGrid.vue';
import AppIcon from '../AppIcon.vue';

const route = useRoute();
const { setup, fieldErrors, isBusy, liveDepartments, isOwner, send, setQuery, askConfirm, loadStaff } = inject('employeesPage');

const form = reactive({
    name: '',
    permissions: null,
});

const deletedDepartments = computed(() => setup.value.departments.filter((department) => department.is_deleted));

// ?dept= holds the open department; "new" adds one.
const isNew = computed(() => route.query.dept === 'new');

const selected = computed(() => {
    if (isNew.value) {
        return null;
    }

    const id = Number(route.query.dept);

    return liveDepartments.value.find((department) => department.department_id === id) ?? liveDepartments.value[0] ?? null;
});

function fillForm() {
    form.name = selected.value?.name ?? '';
    form.permissions = selected.value ? copyPermissions(selected.value.permissions) : blankPermissions(setup.value.areas);
}

watch([selected, isNew, setup], fillForm, { immediate: true });

async function save() {
    const body = { name: form.name.trim(), permissions: form.permissions };

    const isDone = isNew.value
        ? await send('/v1/client/departments', { method: 'POST', body }, 'setup')
        : await send(`/v1/client/departments/${selected.value.department_id}`, { method: 'PUT', body }, 'setup');

    if (!isDone) {
        return;
    }

    // A new department opens after saving; everyone in a changed one shows the new access.
    const saved = liveDepartments.value.find((department) => department.name.toLowerCase() === body.name.toLowerCase());
    setQuery({ dept: saved?.department_id });
    loadStaff();
}

function askDelete() {
    const department = selected.value;

    askConfirm(`Delete ${department.name}?`, 'You can restore it later from Deleted departments.', 'Delete', async () => {
        const isDone = await send(`/v1/client/departments/${department.department_id}`, { method: 'DELETE' }, 'setup');
        if (isDone) {
            setQuery({ dept: null });
        }
    });
}

function restore(department) {
    send(`/v1/client/departments/${department.department_id}/restore`, { method: 'POST' }, 'setup');
}

function peopleText(department) {
    return `${department.people} ${department.people === 1 ? 'person' : 'people'}`;
}

function levelText(department, area) {
    const level = department.permissions.areas[area];

    return level === 'none' ? '—' : level.charAt(0).toUpperCase() + level.slice(1);
}

function isSelected(department) {
    return !isNew.value && selected.value?.department_id === department.department_id;
}
</script>

<template>
    <div class="row between mb">
        <div class="t-sub">
            {{ isOwner
                ? 'Pick a department to change it — everyone in it gets the change at once.'
                : 'Departments are set by the account owner; here is what each one opens.' }}
        </div>
        <button v-if="isOwner" type="button" class="btn" @click="setQuery({ dept: 'new' })">
            <AppIcon name="plus" />Add department
        </button>
    </div>

    <div class="grid g4">
        <button
            v-for="department in liveDepartments"
            :key="department.department_id"
            type="button"
            :class="['card', 'dept', { active: isSelected(department) }]"
            :disabled="!isOwner"
            @click="setQuery({ dept: department.department_id })"
        >
            <div class="row between">
                <b>{{ department.name }}</b>
                <span class="badge">{{ peopleText(department) }}</span>
            </div>
            <div class="t-sub mt-s">
                <span v-if="department.permissions.money" class="badge ok">Sees money</span>
                <span v-else>No money</span>
            </div>
        </button>
    </div>

    <form v-if="isOwner && (isNew || selected)" class="card mt" novalidate @submit.prevent="save">
        <div class="card-head">
            <h2>
                <AppIcon name="shield" />
                {{ isNew ? 'New department' : `${selected.name} — what they can open` }}
            </h2>
        </div>

        <div :class="['field', 'mb', { err: fieldErrors.name }]" style="max-width: 360px">
            <label for="dept-name">Name</label>
            <input id="dept-name" v-model="form.name" maxlength="50" required>
            <div v-if="fieldErrors.name" class="hint">{{ fieldErrors.name[0] }}</div>
        </div>

        <div class="t-sub mb">
            None = hidden · View = can look · Edit = daily work ·
            Approve = edit + approve returns, big discounts, stock adjustments, cancellations.
        </div>

        <AccessGrid v-model="form.permissions" :areas="setup.areas" :levels="setup.levels" />

        <div class="row mt" style="justify-content: flex-end">
            <button
                v-if="!isNew && !selected.is_system"
                type="button"
                class="btn danger"
                :disabled="isBusy"
                @click="askDelete"
            >
                Delete
            </button>
            <span v-else-if="!isNew" class="t-sub grow">
                One of the four ready departments: change it freely, it can't be deleted.
            </span>
            <button type="submit" class="btn primary" :disabled="isBusy">
                <AppIcon name="check" />{{ isBusy ? 'Saving…' : 'Save department' }}
            </button>
        </div>
    </form>

    <div class="card flush mt">
        <div class="card-head"><h2>All departments at a glance</h2></div>
        <div class="table-wrap">
            <table class="perm">
                <thead>
                    <tr>
                        <th>Area</th>
                        <th v-for="department in liveDepartments" :key="department.department_id">{{ department.name }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="area in setup.areas" :key="area.key">
                        <td>{{ area.label }}</td>
                        <td
                            v-for="department in liveDepartments"
                            :key="department.department_id"
                            :class="{ faint: department.permissions.areas[area.key] === 'none' }"
                        >
                            {{ levelText(department, area.key) }}
                        </td>
                    </tr>
                    <tr>
                        <td><b>Can see money</b></td>
                        <td
                            v-for="department in liveDepartments"
                            :key="department.department_id"
                            :class="department.permissions.money ? 'up' : 'faint'"
                        >
                            {{ department.permissions.money ? '✓' : '—' }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <div v-if="deletedDepartments.length" class="card mt">
        <div class="card-head"><h2>Deleted departments</h2></div>
        <div class="list">
            <div v-for="department in deletedDepartments" :key="department.department_id" class="list-item">
                <div class="grow t-main">{{ department.name }}</div>
                <button v-if="isOwner" type="button" class="btn sm" :disabled="isBusy" @click="restore(department)">Restore</button>
            </div>
        </div>
    </div>
</template>
