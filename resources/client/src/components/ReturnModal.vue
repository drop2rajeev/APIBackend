<script setup>
import { reactive } from 'vue';
import { formatQuantity, useRequest } from '../request.js';
import AppAlert from './AppAlert.vue';

// Request a return from a confirmed sale: how many of each line come back, and whether they go back on the shelf.
const props = defineProps({
    businessId: { type: Number, required: true },
    order: { type: Object, required: true },
});

const emit = defineEmits(['saved', 'close']);

const REASONS = [
    ['damaged', 'Damaged'],
    ['wrong_item', 'Wrong item'],
    ['not_needed', 'Not needed'],
    ['expired', 'Expired'],
    ['other', 'Other'],
];

const { error, fieldErrors, isBusy, send } = useRequest();

const lines = reactive(props.order.items.map((item) => ({
    order_item_id: item.order_item_id,
    product_name: item.product_name,
    unit: item.unit,
    left: Number(item.quantity) - Number(item.returned_quantity),
    quantity: 0,
    is_restocked: true,
})));
const form = reactive({ return_reason: 'damaged', remarks: '' });

async function save() {
    const items = lines.filter((line) => Number(line.quantity) > 0).map(({ order_item_id, quantity, is_restocked }) => ({ order_item_id, quantity, is_restocked }));
    const json = await send(`/v1/client/businesses/${props.businessId}/orders/${props.order.order_id}/returns`, {
        method: 'POST',
        body: { ...form, remarks: form.remarks || null, items },
    });
    if (json) {
        emit('saved', json.data.order_id);
    }
}
</script>

<template>
    <div class="modal-back" @click.self="emit('close')">
        <form class="modal" role="dialog" aria-modal="true" aria-labelledby="return-title" style="width: min(620px, 100%)" novalidate @submit.prevent="save">
            <div class="row between">
                <h2 id="return-title">Return from {{ order.order_no }}</h2>
                <button type="button" class="btn sm ghost" aria-label="Close" @click="emit('close')">✕</button>
            </div>

            <AppAlert :message="error" />

            <table class="mt">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th class="num">Can return</th>
                        <th class="num">Returning</th>
                        <th>Back on shelf</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(line, index) in lines" :key="line.order_item_id">
                        <td>{{ line.product_name }}</td>
                        <td class="num">{{ formatQuantity(line.left) }} {{ line.unit }}</td>
                        <td class="num">
                            <input v-model.number="line.quantity" type="number" min="0" :max="line.left" step="0.001" style="width: 80px" :disabled="line.left <= 0" :aria-label="`Quantity of ${line.product_name} returning`">
                            <div v-if="fieldErrors[`items.${index}.quantity`]" class="t-sub down">{{ fieldErrors[`items.${index}.quantity`][0] }}</div>
                        </td>
                        <td>
                            <label class="row"><input v-model="line.is_restocked" type="checkbox"> {{ line.is_restocked ? 'Yes' : 'Write off' }}</label>
                        </td>
                    </tr>
                </tbody>
            </table>
            <div v-if="fieldErrors.items" class="t-sub down">{{ fieldErrors.items[0] }}</div>

            <div class="form-grid mt">
                <div class="field">
                    <label for="return-reason">Reason</label>
                    <select id="return-reason" v-model="form.return_reason">
                        <option v-for="[value, label] in REASONS" :key="value" :value="value">{{ label }}</option>
                    </select>
                </div>
                <div class="field">
                    <label for="return-remarks">Note <span class="faint">(optional)</span></label>
                    <input id="return-remarks" v-model="form.remarks" maxlength="255">
                </div>
            </div>

            <div class="row mt" style="justify-content: flex-end">
                <button type="button" class="btn" :disabled="isBusy" @click="emit('close')">Cancel</button>
                <button type="submit" class="btn primary" :disabled="isBusy">{{ isBusy ? 'Saving…' : 'Request return' }}</button>
            </div>
        </form>
    </div>
</template>
