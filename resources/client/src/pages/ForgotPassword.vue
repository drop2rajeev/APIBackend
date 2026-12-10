<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { api, formatWait, useWait } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import AuthLayout from '../components/AuthLayout.vue';

const route = useRoute();
const router = useRouter();
const email = ref('');
const error = ref('');
const isBusy = ref(false);
const { secondsLeft: waitSeconds, startFrom: startWait } = useWait('forgot-password', () => email.value);

// A wait set by the API wins over the busy state.
const submitLabel = computed(() => {
    if (waitSeconds.value > 0) {
        return `Try again in ${formatWait(waitSeconds.value)}`;
    }

    return isBusy.value ? 'Sending…' : 'Send reset link';
});

// The "link sent" step lives in ?step=, so a refresh keeps it.
const isSent = computed(() => route.query.step === 'sent');

async function submit() {
    isBusy.value = true;
    error.value = '';
    try {
        await api('/v1/auth/forgot-password', { method: 'POST', body: { email: email.value } });
        router.push({ query: { step: 'sent' } });
    } catch (failure) {
        error.value = failure.message;
        startWait(failure);
    } finally {
        isBusy.value = false;
    }
}
</script>

<template>
    <AuthLayout>
        <template #hero>
            <h1>Locked out? <span class="gradient-text">Back in a minute.</span></h1>
            <p class="muted" style="max-width: 470px; font-size: 15px">We email a link to set a new password. After a reset every device is signed out, so a lost phone can’t keep billing in your name.</p>
            <div class="row mt muted"><AppIcon name="shield" />The link works once and expires soon.</div>
        </template>

        <template v-if="isSent">
            <div class="mail-orb"><AppIcon name="mail" /></div>
            <h1>Check your email</h1>
            <p class="muted">If the email belongs to an account, a link to set a new password is on its way. Nothing there? Check the spam folder.</p>
            <RouterLink class="btn primary lg block mt" to="/login"><AppIcon name="arrow" />Back to sign in</RouterLink>
            <p class="muted mt" style="text-align: center"><RouterLink to="/forgot-password">Use another email</RouterLink></p>
        </template>

        <template v-else>
            <h1>Forgot password</h1>
            <p class="muted mb">Enter your email. If it belongs to an account, a reset link is sent.</p>
            <AppAlert :message="error" />
            <form @submit.prevent="submit">
                <div class="field">
                    <label for="email">Email</label>
                    <input id="email" v-model="email" type="email" placeholder="you@example.com" autocomplete="username" required autofocus>
                </div>
                <button type="submit" class="btn primary lg block" :disabled="isBusy || waitSeconds > 0">
                    <AppIcon name="send" />{{ submitLabel }}
                </button>
            </form>
            <p class="muted mt" style="text-align: center"><RouterLink to="/login">Back to sign in</RouterLink></p>
            <div class="alert info mt" style="font-size: 13px">
                <AppIcon name="shield" />
                <div class="grow">We show the same message whether or not the account exists, so nobody can test which emails are registered.</div>
            </div>
        </template>
    </AuthLayout>
</template>
