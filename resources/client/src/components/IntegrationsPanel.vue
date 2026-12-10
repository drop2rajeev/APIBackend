<script setup>
import { onMounted, reactive, ref } from 'vue';
import { authApi } from '../api.js';
import { useRequest } from '../request.js';
import AppAlert from './AppAlert.vue';
import AppIcon from './AppIcon.vue';

// Owner only: the company's own Razorpay keys for payment links. Saved keys come back masked; a blank secret keeps the saved one.
const { error, notice, fieldErrors, isBusy, send } = useRequest();
const razorpay = ref(null);
const shownSecrets = reactive({ key_secret: false, webhook_secret: false });
const form = reactive({ key_id: '', key_secret: '', webhook_secret: '', is_active: true });

async function load() {
    try {
        const json = await authApi('/v1/client/settings/integrations');
        razorpay.value = json.data.integrations.find((row) => row.provider === 'razorpay') ?? null;
        form.is_active = razorpay.value?.is_active ?? true;
    } catch (failure) {
        error.value = failure.message;
    }
}

async function save() {
    const json = await send('/v1/client/settings/integrations/payment/razorpay', { method: 'PUT', body: { ...form } });
    if (json) {
        razorpay.value = json.data;
        Object.assign(form, { key_id: '', key_secret: '', webhook_secret: '' });
        notice.value = json.message;
    }
}

async function copyWebhook() {
    await navigator.clipboard?.writeText(razorpay.value.webhook_url);
    notice.value = 'Webhook URL copied.';
}

onMounted(load);
</script>

<template>
    <form class="card" style="max-width: 760px" novalidate @submit.prevent="save">
        <div class="card-head">
            <h2>Razorpay · payment links</h2>
            <span v-if="razorpay" :class="['badge', razorpay.is_active ? 'ok' : '']">{{ razorpay.is_active ? `On · ${razorpay.settings?.mode}` : 'Off' }}</span>
        </div>
        <p class="muted">Customers pay into your own Razorpay account. Keys are stored encrypted and never shown again.</p>
        <AppAlert :message="error" />
        <div v-if="notice" class="alert ok"><AppIcon name="check" /><div class="grow">{{ notice }}</div></div>
        <div v-if="razorpay?.last_test_error" class="alert warn"><AppIcon name="alert" /><div class="grow">Last test failed: {{ razorpay.last_test_error }}</div></div>

        <div class="grid g mt" style="grid-template-columns: 1fr 1fr">
            <div :class="['field', { err: fieldErrors.key_id }]">
                <label for="rp-key">Key id</label>
                <input id="rp-key" v-model="form.key_id" autocomplete="off" :placeholder="razorpay?.masked.key_id ?? 'rzp_live_…'">
                <div v-if="fieldErrors.key_id" class="hint">{{ fieldErrors.key_id[0] }}</div>
            </div>
            <div v-for="[field, label] in [['key_secret', 'Key secret'], ['webhook_secret', 'Webhook secret']]" :key="field" :class="['field', { err: fieldErrors[field] }]">
                <label :for="`rp-${field}`">{{ label }}</label>
                <div class="input-group">
                    <input :id="`rp-${field}`" v-model="form[field]" :type="shownSecrets[field] ? 'text' : 'password'" autocomplete="new-password" :placeholder="razorpay?.masked[field] ?? ''" style="flex: 1; min-width: 0">
                    <button type="button" class="addon" :aria-label="shownSecrets[field] ? 'Hide' : 'Show'" @click="shownSecrets[field] = !shownSecrets[field]"><AppIcon name="eye" /></button>
                </div>
                <div v-if="fieldErrors[field]" class="hint">{{ fieldErrors[field][0] }}</div>
            </div>
        </div>

        <div v-if="razorpay?.webhook_url" class="field mt">
            <label for="rp-hook">Webhook URL <span class="faint">(Razorpay → Settings → Webhooks, event payment_link.*)</span></label>
            <div class="input-group">
                <input id="rp-hook" :value="razorpay.webhook_url" readonly style="flex: 1; min-width: 0">
                <button type="button" class="addon" aria-label="Copy" @click="copyWebhook"><AppIcon name="copy" /></button>
            </div>
        </div>

        <div class="row between mt">
            <label class="row"><input v-model="form.is_active" type="checkbox"> Use for payment links</label>
            <button type="submit" class="btn primary" :disabled="isBusy"><AppIcon name="check" />{{ isBusy ? 'Testing…' : 'Save and test' }}</button>
        </div>
    </form>
</template>
