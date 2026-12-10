<script setup>
import { computed, inject, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import PartyForm from '../components/PartyForm.vue';
import { balanceText, PARTY_ROLES } from '../parties.js';
import { formatMoney } from '../request.js';

// Customers and Vendors: the same list over the parties table; the route's meta.role picks which.
const route = useRoute();
const router = useRouter();
const { currentBusiness, access, can } = inject('shell');

const rows = ref([]);
const hasMore = ref(false);
const error = ref('');
const isLoading = ref(false);
const isAdding = ref(false);
const search = ref(route.query.q ?? '');

const role = computed(() => route.meta.role);
const config = computed(() => PARTY_ROLES[role.value]);
const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const page = computed(() => Number(route.query.page ?? 1));
const showsBalance = computed(() => !config.value.isMoney || Boolean(access.value?.money));

function setQuery(changes) {
    router.replace({ query: { ...route.query, page: undefined, ...changes } });
}

async function load() {
    if (!businessId.value) {
        return;
    }

    isLoading.value = true;
    error.value = '';

    const query = new URLSearchParams();
    for (const key of ['q', 'type', 'dues', 'page']) {
        if (route.query[key]) {
            query.set(key, route.query[key]);
        }
    }

    try {
        const json = await authApi(`/v1/client/businesses/${businessId.value}${config.value.listPath}?${query}`);
        rows.value = json.data;
        hasMore.value = json.meta?.has_more ?? false;
    } catch (failure) {
        error.value = failure.message;
    } finally {
        isLoading.value = false;
    }
}

let searchTimer = null;
function onSearch() {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => setQuery({ q: search.value.trim() || undefined }), 350);
}

function openParty(partyId) {
    router.push({ path: config.value.pagePath, query: { business: businessId.value, id: partyId } });
}

function rolesOf(row) {
    return [row.is_customer && 'Customer', row.is_supplier && 'Vendor', row.is_referrer && 'Referrer'].filter(Boolean);
}

watch(() => [businessId.value, role.value, route.query.q, route.query.type, route.query.dues, route.query.page], load, { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <h1>{{ config.title }}</h1>
            <div class="sub">{{ currentBusiness?.name ?? '…' }} · {{ role === 'customers' ? 'customers and referrers, with their dues' : 'suppliers you buy from' }}</div>
        </div>
        <div v-if="can(config.area, 'edit')" class="actions">
            <button type="button" class="btn primary" @click="isAdding = true"><AppIcon name="plus" />Add {{ config.single }}</button>
        </div>
    </div>

    <AppAlert :message="error" />

    <div class="card flush">
        <div class="toolbar">
            <div class="grow">
                <input v-model="search" type="search" placeholder="Name or mobile…" :aria-label="`Search ${config.title.toLowerCase()}`" @input="onSearch">
            </div>
            <select v-if="role === 'customers'" :value="route.query.type ?? ''" aria-label="Type" style="width: auto" @change="setQuery({ type: $event.target.value || undefined })">
                <option value="">Customers and referrers</option>
                <option value="customer">Customers</option>
                <option value="referrer">Referrers</option>
            </select>
            <select v-if="showsBalance" :value="route.query.dues ?? ''" aria-label="Dues" style="width: auto" @change="setQuery({ dues: $event.target.value || undefined })">
                <option value="">Any balance</option>
                <option value="owes">{{ role === 'customers' ? 'Owes you' : 'Advance paid to them' }}</option>
                <option value="owed">{{ role === 'customers' ? 'Advance received' : 'You owe them' }}</option>
            </select>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Mobile</th>
                        <th>GSTIN</th>
                        <th>Roles</th>
                        <th v-if="showsBalance" class="num">Balance</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.party_id" style="cursor: pointer" @click="openParty(row.party_id)">
                        <td class="t-main">{{ row.name }}</td>
                        <td>{{ row.phone ?? '—' }}</td>
                        <td class="mono">{{ row.gstin ?? '—' }}</td>
                        <td><span v-for="label in rolesOf(row)" :key="label" class="badge">{{ label }}</span></td>
                        <td v-if="showsBalance" :class="['num', { down: Number(row.balance_amount) !== 0 }]">
                            {{ balanceText(row.balance_amount, formatMoney, role) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p v-if="!isLoading && rows.length === 0 && !error" class="muted" style="padding: 16px">Nothing to show yet.</p>

        <div v-if="page > 1 || hasMore" class="row" style="justify-content: center; padding: 12px">
            <button type="button" class="btn sm" :disabled="page <= 1 || isLoading" @click="setQuery({ page: page - 1 > 1 ? page - 1 : undefined })">Previous</button>
            <span class="t-sub">Page {{ page }}</span>
            <button type="button" class="btn sm" :disabled="!hasMore || isLoading" @click="setQuery({ page: page + 1 })">Next</button>
        </div>
    </div>

    <PartyForm
        v-if="isAdding && businessId"
        :business-id="businessId"
        :role="role"
        @saved="(party) => openParty(party.party_id)"
        @close="isAdding = false"
    />
</template>
