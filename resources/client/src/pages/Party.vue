<script setup>
import { computed, inject, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AddressFields from '../components/AddressFields.vue';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import ConfirmModal from '../components/ConfirmModal.vue';
import HistoryList from '../components/HistoryList.vue';
import PartyForm from '../components/PartyForm.vue';
import { balanceText, PARTY_ROLES } from '../parties.js';
import { formatMoney, useRequest } from '../request.js';

// One customer or vendor: details, addresses, history; the route's meta.role picks which.
const route = useRoute();
const router = useRouter();
const { currentBusiness, isOwner, access, can } = inject('shell');
const { error, notice, fieldErrors, isBusy, send, clearMessages } = useRequest();

const party = ref(null);
const isEditing = ref(false);
const isConfirmingDelete = ref(false);
const editingAddress = ref(null);
const addressForm = reactive({ label: '', address_line1: '', address_line2: '', city: '', state_code: '', pincode: '', is_default: false });

const role = computed(() => route.meta.role);
const config = computed(() => PARTY_ROLES[role.value]);
const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const partyId = computed(() => Number(route.query.id) || null);
const basePath = computed(() => `/v1/client/businesses/${businessId.value}${config.value.listPath}/${partyId.value}`);
const canEdit = computed(() => can(config.value.area, 'edit'));
const canSeeHistory = computed(() => isOwner.value || access.value?.role === 'partner');
const tab = computed(() => (route.query.tab === 'history' && canSeeHistory.value ? 'history' : 'details'));

async function load() {
    if (!businessId.value || !partyId.value) {
        return;
    }

    const json = await send(basePath.value);
    party.value = json?.data ?? party.value;
}

function onSaved(saved, message) {
    isEditing.value = false;
    party.value = saved;
    notice.value = message;
}

/** "new" opens an empty address box; an address opens a copy of itself. */
function openAddress(address) {
    clearMessages();
    Object.assign(addressForm, { label: '', address_line1: '', address_line2: '', city: '', state_code: '', pincode: '', is_default: false });
    if (address !== 'new') {
        for (const key of Object.keys(addressForm)) {
            addressForm[key] = address[key] ?? (key === 'is_default' ? false : '');
        }
    }
    editingAddress.value = address;
}

async function saveAddress() {
    const isNew = editingAddress.value === 'new';
    const path = isNew ? `${basePath.value}/addresses` : `${basePath.value}/addresses/${editingAddress.value.party_address_id}`;
    const json = await send(path, { method: isNew ? 'POST' : 'PUT', body: { ...addressForm } });

    if (json) {
        party.value = json.data;
        editingAddress.value = null;
    }
}

async function deleteAddress(address) {
    const json = await send(`${basePath.value}/addresses/${address.party_address_id}`, { method: 'DELETE' });
    party.value = json?.data ?? party.value;
}

async function deleteParty() {
    const json = await send(basePath.value, { method: 'DELETE' });
    isConfirmingDelete.value = false;
    if (json) {
        router.replace({ path: config.value.listPath, query: { business: businessId.value } });
    }
}

function addressText(address) {
    return [address.address_line1, address.address_line2, address.city, address.pincode].filter(Boolean).join(', ');
}

watch(() => [businessId.value, partyId.value, role.value], load, { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <div class="crumbs">
                <RouterLink :to="{ path: config.listPath, query: { business: businessId } }">{{ config.title }}</RouterLink>
            </div>
            <h1>{{ party?.name ?? '…' }}</h1>
            <div v-if="party" class="sub">
                {{ [party.phone, party.email].filter(Boolean).join(' · ') || 'No contact saved' }}
            </div>
        </div>
        <div v-if="party" class="actions">
            <button v-if="canEdit" type="button" class="btn" @click="isEditing = true"><AppIcon name="settings" />Edit</button>
            <button v-if="can(config.area, 'approve')" type="button" class="btn danger" @click="isConfirmingDelete = true">Delete</button>
        </div>
    </div>

    <div class="tabs" role="tablist">
        <button type="button" role="tab" :aria-selected="tab === 'details'" :class="{ active: tab === 'details' }" @click="router.replace({ query: { ...route.query, tab: undefined } })">
            Details
        </button>
        <button
            v-if="canSeeHistory"
            type="button"
            role="tab"
            :aria-selected="tab === 'history'"
            :class="{ active: tab === 'history' }"
            @click="router.replace({ query: { ...route.query, tab: 'history' } })"
        >
            History
        </button>
    </div>

    <AppAlert :message="error" />
    <div v-if="notice" class="alert ok"><AppIcon name="check" /><div class="grow">{{ notice }}</div></div>

    <section v-if="party && tab === 'details'" class="grid g-side">
        <div class="card">
            <div class="card-head"><h2>Details</h2></div>
            <dl class="dl">
                <dt>Roles</dt>
                <dd>{{ [party.is_customer && 'Customer', party.is_supplier && 'Vendor', party.is_referrer && 'Referrer'].filter(Boolean).join(', ') }}</dd>
                <dt>GSTIN</dt>
                <dd class="mono">{{ party.gstin ?? '—' }}</dd>
                <template v-if="'balance_amount' in party">
                    <dt>Balance</dt>
                    <dd>{{ balanceText(party.balance_amount, formatMoney, role) }}</dd>
                </template>
                <template v-if="party.referred_by">
                    <dt>Referred by</dt>
                    <dd>{{ party.referred_by.name }}</dd>
                </template>
            </dl>
        </div>

        <div class="card">
            <div class="card-head">
                <h2>Addresses</h2>
                <button v-if="canEdit" type="button" class="btn sm" @click="openAddress('new')"><AppIcon name="plus" />Add</button>
            </div>
            <div class="list">
                <div v-for="address in party.addresses" :key="address.party_address_id" class="list-item" style="align-items: flex-start">
                    <div class="grow" style="flex: 1">
                        <div class="t-main">
                            {{ address.label ?? 'Address' }}
                            <span v-if="address.is_default" class="badge brand">Default</span>
                        </div>
                        <div class="t-sub">{{ addressText(address) }}</div>
                    </div>
                    <div v-if="canEdit" class="row">
                        <button type="button" class="btn sm" @click="openAddress(address)">Edit</button>
                        <button type="button" class="btn sm danger" :disabled="isBusy" @click="deleteAddress(address)">Delete</button>
                    </div>
                </div>
            </div>
            <p v-if="party.addresses.length === 0" class="muted">No address yet.</p>
        </div>
    </section>

    <HistoryList v-else-if="party && tab === 'history'" :path="`${basePath}/history`" />

    <div v-if="editingAddress" class="modal-back" @click.self="editingAddress = null">
        <form class="modal" role="dialog" aria-modal="true" aria-labelledby="address-title" style="width: min(600px, 100%)" novalidate @submit.prevent="saveAddress">
            <div class="row between">
                <h2 id="address-title">{{ editingAddress === 'new' ? 'Add address' : 'Edit address' }}</h2>
                <button type="button" class="btn sm ghost" aria-label="Close" @click="editingAddress = null">✕</button>
            </div>
            <AppAlert :message="error" />
            <div class="field mt">
                <label for="address-label">Label <span class="faint">(Home, Office, Clinic…)</span></label>
                <input id="address-label" v-model="addressForm.label" maxlength="30">
            </div>
            <AddressFields :address="addressForm" :field-errors="fieldErrors" />
            <label class="check mt"><input v-model="addressForm.is_default" type="checkbox"> Default: preselected on new bills</label>
            <div class="row mt" style="justify-content: flex-end">
                <button type="button" class="btn" :disabled="isBusy" @click="editingAddress = null">Cancel</button>
                <button type="submit" class="btn primary" :disabled="isBusy">Save address</button>
            </div>
        </form>
    </div>

    <PartyForm
        v-if="isEditing"
        :business-id="businessId"
        :role="role"
        :party="party"
        @saved="onSaved"
        @close="isEditing = false"
    />

    <ConfirmModal
        v-if="isConfirmingDelete"
        :title="`Delete ${party.name}?`"
        text="Only someone with no dues can be deleted. Past bills keep their details."
        action="Delete"
        :is-busy="isBusy"
        @confirm="deleteParty"
        @cancel="isConfirmingDelete = false"
    />
</template>
