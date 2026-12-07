<script setup>
import { onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { api, ownApiUrl } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import AuthLayout from '../components/AuthLayout.vue';

// Normalised first, so a "../" cannot walk out of the verify endpoint.
const url = ownApiUrl(String(useRoute().query.url ?? ''), '/v1/auth/verify-email/');
const result = ref(url ? null : { type: 'bad', message: 'This verification link is invalid. Sign in to get a new one.' });

onMounted(() => {
    if (url) {
        api(url)
            .then((json) => (result.value = { type: 'ok', message: `${json.message}. You can sign in now.` }))
            .catch((failure) => (result.value = { type: 'bad', message: failure.message }));
    }
});
</script>

<template>
    <AuthLayout>
        <template #hero>
            <h1>One step <span class="gradient-text">to your desk.</span></h1>
            <p class="muted" style="max-width: 470px; font-size: 15px">Verifying your email proves it is yours; after that you can sign in and set up your business.</p>
        </template>

        <div class="mail-orb"><AppIcon name="mail" /></div>
        <h1>Verify email</h1>
        <p class="muted mb">{{ result ? 'Email verification' : 'Checking your link…' }}</p>
        <template v-if="result">
            <AppAlert :type="result.type" :message="result.message" />
            <RouterLink class="btn primary lg block" to="/login"><AppIcon name="arrow" />Go to sign in</RouterLink>
        </template>
    </AuthLayout>
</template>
