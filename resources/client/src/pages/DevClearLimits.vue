<script setup>
import { ref } from 'vue';
import { api, clearWaits } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import AuthLayout from '../components/AuthLayout.vue';

const result = ref({ type: 'bad', message: '' });
const isBusy = ref(false);

async function clearLimits() {
    isBusy.value = true;
    try {
        const json = await api('/v1/dev/clear-limits', { method: 'POST' });
        // The browser's waits go only once the API says it cleared its own.
        if (json.data === true) {
            clearWaits();
            result.value = { type: 'ok', message: json.message };
        } else {
            result.value = { type: 'bad', message: 'The API did not clear the limits; nothing was changed here.' };
        }
    } catch (failure) {
        result.value = { type: 'bad', message: failure.message };
    } finally {
        isBusy.value = false;
    }
}
</script>

<template>
    <AuthLayout>
        <h1>Clear limits</h1>
        <p class="muted mb">Testing only: unlocks every email and network in the API, then this browser’s waits.</p>
        <AppAlert :type="result.type" :message="result.message" />
        <button type="button" class="btn primary lg block" :disabled="isBusy" @click="clearLimits">
            <AppIcon name="lock" />{{ isBusy ? 'Clearing…' : 'Clear all limits' }}
        </button>
        <p class="muted mt" style="text-align: center"><RouterLink to="/login">Back to sign in</RouterLink></p>
    </AuthLayout>
</template>
