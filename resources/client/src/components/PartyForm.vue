<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { authApi } from '../api.js';
import { PARTY_ROLES } from '../parties.js';
import { useRequest } from '../request.js';
import AppAlert from './AppAlert.vue';
import AddressFields from './AddressFields.vue';

// Add or edit a customer / vendor; a new one can bring its first address.
const props = defineProps({
    businessId: { type: Number, required: true },
    role: { type: String, required: true },
    party: { type: Object, default: null },
});

const emit = defineEmits(['saved', 'close']);

const { error, fieldErrors, isBusy, send } = useRequest();
const config = PARTY_ROLES[props.role];
const isNew = !props.party;
const referrers = ref([]);

const form = reactive({
    name: '',
    phone: '',
    email: '',
    gstin: '',
    is_customer: props.role === 'customers',
    is_supplier: props.role === 'vendors',
    is_referrer: false,
    referred_by_party_id: null,
});
const address = reactive({ address_line1: '', address_line2: '', city: '', state_code: '', pincode: '' });

const title = computed(() => (isNew ? `Add ${config.single}` : `Edit ${config.single}`));

function hintOf(field) {
    return fieldErrors.value[field]?.[0] ?? '';
}

async function save() {
    const body = { ...form };
    if (isNew && address.address_line1.trim()) {
        body.address = { ...address };
    }

    const path = `/v1/client/businesses/${props.businessId}${config.listPath}`;
    const json = isNew
        ? await send(path, { method: 'POST', body })
        : await send(`${path}/${props.party.party_id}`, { method: 'PUT', body });

    if (json) {
        emit('saved', json.data, json.message);
    }
}

onMounted(async () => {
    if (!isNew) {
        for (const key of Object.keys(form)) {
            form[key] = props.party[key] ?? (typeof form[key] === 'boolean' ? false : '');
        }
        form.referred_by_party_id = props.party.referred_by_party_id;
    }

    // Who referred a customer: chosen from the referrers already saved.
    if (props.role === 'customers') {
        const json = await authApi(`/v1/client/businesses/${props.businessId}/customers?type=referrer`).catch(() => null);
        referrers.value = (json?.data ?? []).filter((referrer) => referrer.party_id !== props.party?.party_id);
    }
});
</script>

<template>
    <div class="modal-back" @click.self="emit('close')">
        <form
            class="modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="party-title"
            style="width: min(680px, 100%)"
            novalidate
            @submit.prevent="save"
        >
            <div class="row between">
                <h2 id="party-title">{{ title }}</h2>
                <button type="button" class="btn sm ghost" aria-label="Close" @click="emit('close')">✕</button>
            </div>

            <AppAlert :message="error" />

            <div class="form-grid mt">
                <div :class="['field', 'full', { err: hintOf('name') }]">
                    <label for="party-name">Name</label>
                    <input id="party-name" v-model="form.name" maxlength="150" required autofocus>
                    <div v-if="hintOf('name')" class="hint">{{ hintOf('name') }}</div>
                </div>

                <div :class="['field', { err: hintOf('phone') }]">
                    <label for="party-phone">Mobile</label>
                    <input id="party-phone" v-model="form.phone" type="tel" maxlength="20" inputmode="tel">
                    <div v-if="hintOf('phone')" class="hint">{{ hintOf('phone') }}</div>
                </div>

                <div :class="['field', { err: hintOf('email') }]">
                    <label for="party-email">Email <span class="faint">(optional)</span></label>
                    <input id="party-email" v-model="form.email" type="email" maxlength="150">
                    <div v-if="hintOf('email')" class="hint">{{ hintOf('email') }}</div>
                </div>

                <div :class="['field', { err: hintOf('gstin') }]">
                    <label for="party-gstin">GSTIN <span class="faint">(optional)</span></label>
                    <input id="party-gstin" v-model="form.gstin" maxlength="15" style="text-transform: uppercase">
                    <div v-if="hintOf('gstin')" class="hint">{{ hintOf('gstin') }}</div>
                </div>

                <div v-if="role === 'customers'" :class="['field', { err: hintOf('referred_by_party_id') }]">
                    <label for="party-referrer">Referred by <span class="faint">(for information)</span></label>
                    <select id="party-referrer" v-model="form.referred_by_party_id">
                        <option :value="null">Nobody</option>
                        <option v-for="referrer in referrers" :key="referrer.party_id" :value="referrer.party_id">{{ referrer.name }}</option>
                    </select>
                    <div v-if="hintOf('referred_by_party_id')" class="hint">{{ hintOf('referred_by_party_id') }}</div>
                </div>

                <div :class="['field', 'full', { err: hintOf('is_customer') }]">
                    <label>Roles</label>
                    <label class="check"><input v-model="form.is_customer" type="checkbox"> Customer: buys from you</label>
                    <label class="check"><input v-model="form.is_supplier" type="checkbox"> Vendor: sells to you</label>
                    <label class="check"><input v-model="form.is_referrer" type="checkbox"> Referrer: brings customers (electrician, doctor, agent)</label>
                    <div v-if="hintOf('is_customer')" class="hint">{{ hintOf('is_customer') }}</div>
                </div>
            </div>

            <template v-if="isNew">
                <h3 class="mt">Address <span class="faint">(optional)</span></h3>
                <AddressFields :address="address" :field-errors="fieldErrors" prefix="address." />
            </template>

            <div class="row mt" style="justify-content: flex-end">
                <button type="button" class="btn" :disabled="isBusy" @click="emit('close')">Cancel</button>
                <button type="submit" class="btn primary" :disabled="isBusy">{{ isBusy ? 'Saving…' : 'Save' }}</button>
            </div>
        </form>
    </div>
</template>
