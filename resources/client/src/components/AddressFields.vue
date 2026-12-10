<script setup>
import { onMounted, ref } from 'vue';
import { authApi } from '../api.js';

// The address inputs shared by the party form and the address box; states come from the API, like the business form.
const props = defineProps({
    address: { type: Object, required: true },
    fieldErrors: { type: Object, default: () => ({}) },
    prefix: { type: String, default: '' },
});

const states = ref([]);

function hintOf(field) {
    return props.fieldErrors[`${props.prefix}${field}`]?.[0] ?? '';
}

onMounted(async () => {
    const json = await authApi('/v1/client/businesses/options').catch(() => null);
    states.value = json?.data.states ?? [];
});
</script>

<template>
    <div class="form-grid mt">
        <div :class="['field', 'full', { err: hintOf('address_line1') }]">
            <label :for="`${prefix}line1`">Building, street</label>
            <input :id="`${prefix}line1`" v-model="address.address_line1" maxlength="191">
            <div v-if="hintOf('address_line1')" class="hint">{{ hintOf('address_line1') }}</div>
        </div>
        <div class="field full">
            <label :for="`${prefix}line2`">Area, landmark <span class="faint">(optional)</span></label>
            <input :id="`${prefix}line2`" v-model="address.address_line2" maxlength="191">
        </div>
        <div :class="['field', { err: hintOf('city') }]">
            <label :for="`${prefix}city`">City</label>
            <input :id="`${prefix}city`" v-model="address.city" maxlength="100">
            <div v-if="hintOf('city')" class="hint">{{ hintOf('city') }}</div>
        </div>
        <div :class="['field', { err: hintOf('state_code') }]">
            <label :for="`${prefix}state`">State <span class="faint">(decides CGST + SGST or IGST)</span></label>
            <select :id="`${prefix}state`" v-model="address.state_code">
                <option value="">Not set</option>
                <option v-for="state in states" :key="state.state_code" :value="state.state_code">{{ state.name }}</option>
            </select>
        </div>
        <div :class="['field', { err: hintOf('pincode') }]">
            <label :for="`${prefix}pincode`">PIN code</label>
            <input :id="`${prefix}pincode`" v-model="address.pincode" maxlength="10" inputmode="numeric">
            <div v-if="hintOf('pincode')" class="hint">{{ hintOf('pincode') }}</div>
        </div>
    </div>
</template>
