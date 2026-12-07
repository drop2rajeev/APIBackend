<script setup>
import { onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { api, device, setSession, socialStateKey } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AuthLayout from '../components/AuthLayout.vue';

const route = useRoute();
const error = ref('');

onMounted(() => {
    const provider = String(route.params.provider);
    const code = route.query.code;
    const state = route.query.state;
    const storedState = sessionStorage.getItem(socialStateKey(provider));

    if (route.query.error) {
        error.value = 'The sign-in was cancelled. Please start again.';

        return;
    }
    // Login-CSRF check: only a sign-in this browser started may finish here.
    if (!['google', 'github'].includes(provider) || !code || !state || state !== storedState) {
        error.value = 'This sign-in could not be confirmed. Please start again from the sign-in page.';

        return;
    }

    sessionStorage.removeItem(socialStateKey(provider));
    // App.vue sends the page to / once the session is stored.
    api(`/v1/auth/social/${provider}/callback`, { method: 'POST', body: { code, state, ...device() } })
        .then((json) => setSession(json.data))
        .catch((failure) => (error.value = failure.message));
});
</script>

<template>
    <AuthLayout>
        <h1>Signing you in</h1>
        <p class="muted mb">{{ error ? 'The sign-in did not finish.' : 'One moment…' }}</p>
        <template v-if="error">
            <AppAlert :message="error" />
            <RouterLink class="btn primary lg block" to="/login">Back to sign in</RouterLink>
        </template>
    </AuthLayout>
</template>
