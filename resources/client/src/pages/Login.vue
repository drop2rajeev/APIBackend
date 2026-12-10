<script setup>
import { computed, reactive, ref } from 'vue';
import { api, device, formatWait, setSession, useWait } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import AuthLayout from '../components/AuthLayout.vue';
import PasswordInput from '../components/PasswordInput.vue';
import SocialButtons from '../components/SocialButtons.vue';

const notice = window.history.state?.notice ?? '';
const form = reactive({ email: '', password: '' });
const result = ref({ type: 'bad', message: '' });
const isBusy = ref(false);
const { secondsLeft: waitSeconds, startFrom: startWait } = useWait('login', () => form.email);

// A wait set by the API wins over the busy state.
const submitLabel = computed(() => {
    if (waitSeconds.value > 0) {
        return `Try again in ${formatWait(waitSeconds.value)}`;
    }

    return isBusy.value ? 'Signing in…' : 'Sign in';
});

async function submit() {
    isBusy.value = true;
    result.value = { type: 'bad', message: '' };
    try {
        const json = await api('/v1/auth/login', { method: 'POST', body: { ...form, ...device() } });
        // App.vue sends the page to / once the session is stored.
        setSession(json.data);
    } catch (failure) {
        // 403: the email is not verified yet and a new link was just sent.
        result.value = { type: failure.status === 403 ? 'info' : 'bad', message: failure.message };
        startWait(failure);
        isBusy.value = false;
    }
}
</script>

<template>
    <AuthLayout>
        <template #hero>
            <h1>Every shop, every rupee, <span class="gradient-text">one desk.</span></h1>
            <ul class="hero-list">
                <li><AppIcon name="shield" /><span><b>Verified email</b> — every account proves its email before it can sign in.</span></li>
                <li><AppIcon name="lock" /><span><b>Locked after repeated wrong passwords</b> — or reset it to get back in.</span></li>
                <li><AppIcon name="clock" /><span><b>Idle sign-out</b> — on every device you use.</span></li>
            </ul>
        </template>

        <h1>Welcome back</h1>
        <p class="muted mb">Sign in to manage your businesses.</p>

        <AppAlert type="ok" :message="notice" />
        <AppAlert :type="result.type" :message="result.message" />

        <form @submit.prevent="submit">
            <div class="field">
                <label for="email">Email</label>
                <input
                    id="email"
                    v-model="form.email"
                    type="email"
                    placeholder="you@example.com"
                    autocomplete="username"
                    required
                    autofocus
                >
            </div>
            <div class="field">
                <div class="row between">
                    <label for="password">Password</label>
                    <RouterLink to="/forgot-password" style="font-size: 12px; margin-bottom: 6px">Forgot password?</RouterLink>
                </div>
                <PasswordInput id="password" v-model="form.password" autocomplete="current-password" required />
            </div>
            <button type="submit" class="btn primary lg block" :disabled="isBusy || waitSeconds > 0">
                <AppIcon name="arrow" />{{ submitLabel }}
            </button>
        </form>

        <SocialButtons
            divider-first
            :disabled="isBusy"
            @busy="isBusy = $event"
            @error="result = { type: 'bad', message: $event }"
        />

        <p class="muted mt" style="text-align: center">New to BizDesk? <RouterLink to="/signup">Create an account</RouterLink></p>
    </AuthLayout>
</template>
