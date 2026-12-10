<script setup>
import { ref, watch } from 'vue';
import { authApi } from '../api.js';
import AppAlert from './AppAlert.vue';
import AppIcon from './AppIcon.vue';
import ConfirmModal from './ConfirmModal.vue';

const props = defineProps({
    businessId: { type: Number, required: true },
    canEdit: { type: Boolean, default: false },
});

const categories = ref([]);
const newName = ref('');
const editingId = ref(null);
const editingName = ref('');
const deleting = ref(null);
const error = ref('');
const notice = ref('');
const fieldError = ref('');
const isBusy = ref(false);
const isLoading = ref(false);

const basePath = () => `/v1/client/businesses/${props.businessId}/categories`;

async function load() {
    isLoading.value = true;
    error.value = '';

    try {
        categories.value = (await authApi(basePath())).data;
    } catch (failure) {
        error.value = failure.message;
    } finally {
        isLoading.value = false;
    }
}

/** Every change answers with the fresh list; a 422 shows under the name box. */
async function send(path, request) {
    isBusy.value = true;
    error.value = '';
    notice.value = '';
    fieldError.value = '';

    try {
        const json = await authApi(path, request);
        categories.value = json.data;
        notice.value = json.message;

        return true;
    } catch (failure) {
        const isFieldError = failure.status === 422 && failure.errors?.name;
        fieldError.value = isFieldError ? failure.errors.name[0] : '';
        error.value = isFieldError ? '' : failure.message;

        return false;
    } finally {
        isBusy.value = false;
    }
}

async function add() {
    const isDone = await send(basePath(), { method: 'POST', body: { name: newName.value } });
    if (isDone) {
        newName.value = '';
    }
}

function startRename(category) {
    editingId.value = category.category_id;
    editingName.value = category.name;
    fieldError.value = '';
}

async function rename() {
    const path = `${basePath()}/${editingId.value}`;
    const isDone = await send(path, { method: 'PATCH', body: { name: editingName.value } });
    if (isDone) {
        editingId.value = null;
    }
}

async function confirmDelete() {
    const isDone = await send(`${basePath()}/${deleting.value.category_id}`, { method: 'DELETE' });
    if (isDone) {
        deleting.value = null;
    }
}

watch(() => props.businessId, load, { immediate: true });
</script>

<template>
    <div class="card">
        <div class="card-head">
            <h2>Product categories</h2>
            <span v-if="!canEdit" class="badge">View only</span>
        </div>

        <AppAlert :message="error" />
        <div v-if="notice" class="alert ok">
            <AppIcon name="check" />
            <div class="grow">{{ notice }}</div>
        </div>

        <form v-if="canEdit" class="row" novalidate @submit.prevent="add">
            <div :class="['field', 'grow', { err: fieldError && editingId === null }]" style="flex: 1">
                <input v-model="newName" maxlength="100" placeholder="New category, e.g. Medicines" aria-label="New category name">
                <div v-if="fieldError && editingId === null" class="hint">{{ fieldError }}</div>
            </div>
            <button type="submit" class="btn primary" :disabled="isBusy || !newName.trim()">
                <AppIcon name="plus" />Add
            </button>
        </form>

        <div class="list mt">
            <div v-for="category in categories" :key="category.category_id" class="list-item">
                <form
                    v-if="editingId === category.category_id"
                    class="row grow"
                    style="flex: 1"
                    novalidate
                    @submit.prevent="rename"
                >
                    <div :class="['field', 'grow', { err: fieldError }]" style="flex: 1">
                        <input v-model="editingName" maxlength="100" aria-label="Category name">
                        <div v-if="fieldError" class="hint">{{ fieldError }}</div>
                    </div>
                    <button type="submit" class="btn sm primary" :disabled="isBusy || !editingName.trim()">Save</button>
                    <button type="button" class="btn sm" :disabled="isBusy" @click="editingId = null">Cancel</button>
                </form>

                <template v-else>
                    <div class="grow t-main" style="flex: 1">{{ category.name }}</div>
                    <div v-if="canEdit" class="row">
                        <button type="button" class="btn sm" :disabled="isBusy" @click="startRename(category)">Rename</button>
                        <button type="button" class="btn sm danger" :disabled="isBusy" @click="deleting = category">Delete</button>
                    </div>
                </template>
            </div>
        </div>

        <p v-if="!isLoading && categories.length === 0 && !error" class="muted mt">No categories yet.</p>
    </div>

    <ConfirmModal
        v-if="deleting"
        :title="`Delete ${deleting.name}?`"
        text="The category is removed from this business."
        action="Delete"
        :is-busy="isBusy"
        @confirm="confirmDelete"
        @cancel="deleting = null"
    />
</template>
