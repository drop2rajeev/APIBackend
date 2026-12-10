<script setup>
import { computed, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { api, formatWait, useWait } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import AuthLayout from '../components/AuthLayout.vue';
import PasswordInput from '../components/PasswordInput.vue';
import SocialButtons from '../components/SocialButtons.vue';

const route = useRoute();
const router = useRouter();
const form = reactive({ name: '', email: '', password: '', password_confirmation: '' });
const error = ref('');
const isBusy = ref(false);
const { secondsLeft: waitSeconds, startFrom: startWait } = useWait('signup', () => form.email);

// A wait set by the API wins over the busy state.
const submitLabel = computed(() => {
    if (waitSeconds.value > 0) {
        return `Try again in ${formatWait(waitSeconds.value)}`;
    }

    return isBusy.value ? 'Creating…' : 'Create account';
});

// The "check your email" step lives in ?step=, so a refresh keeps it.
const isSent = computed(() => route.query.step === 'check-email');

async function submit() {
    isBusy.value = true;
    error.value = '';
    try {
        // Same answer whether or not the email already has an account.
        await api('/v1/auth/register', { method: 'POST', body: { ...form } });
        router.push({ query: { step: 'check-email' } });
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
            <h1>Create your <span class="gradient-text">account.</span></h1>
            <p class="muted" style="max-width: 470px; font-size: 15px">Create your login and verify your email. Setting up your business comes next.</p>
            <div class="card mt" style="max-width: 470px">
                <div class="steps" style="margin: 0">
                    <div :class="{ active: !isSent }">1 · Account</div>
                    <div :class="{ active: isSent }">2 · Verify email</div>
                    <div>3 · Business</div>
                </div>
            </div>
            <div class="row mt muted"><AppIcon name="shield" />Your password is hashed; we never see or share it.</div>
        </template>

        <template v-if="isSent">
            <div class="mail-orb"><AppIcon name="mail" /></div>
            <h1>Check your email</h1>
            <p class="muted">If this email can be used, we have sent it a message. Open the link in it to verify your email, then sign in.</p>
            <p class="muted">Nothing there? Check the spam folder. Signing in with an unverified email also sends a new link.</p>
            <RouterLink class="btn primary lg block mt" to="/login"><AppIcon name="arrow" />Go to sign in</RouterLink>
            <p class="muted mt" style="text-align: center"><RouterLink to="/signup">Use another email</RouterLink></p>
        </template>

        <template v-else>
            <h1>Create your account</h1>
            <p class="muted mb">One login for every business you own or work in.</p>

            <SocialButtons
                verb="Sign up"
                divider="or with email"
                :disabled="isBusy"
                @busy="isBusy = $event"
                @error="error = $event"
            />

            <AppAlert :message="error" />

            <form @submit.prevent="submit">
                <div class="field">
                    <label for="name">Full name</label>
                    <input id="name" v-model="form.name" autocomplete="name" required autofocus>
                </div>
                <div class="field">
                    <label for="email">Email</label>
                    <input id="email" v-model="form.email" type="email" placeholder="you@example.com" autocomplete="email" required>
                </div>
                <div class="field">
                    <label for="password">Password</label>
                    <PasswordInput id="password" v-model="form.password" autocomplete="new-password" required />
                    <div class="hint">8 to 72 characters · a longer one with a number and a symbol is stronger</div>
                </div>
                <div class="field">
                    <label for="password_confirmation">Confirm password</label>
                    <PasswordInput id="password_confirmation" v-model="form.password_confirmation" autocomplete="new-password" required />
                </div>
                <button type="submit" class="btn primary lg block" :disabled="isBusy || waitSeconds > 0">
                    <AppIcon name="arrow" />{{ submitLabel }}
                </button>
            </form>

            <p class="muted mt" style="text-align: center">Already have an account? <RouterLink to="/login">Sign in</RouterLink></p>
        </template>
    </AuthLayout>
</template>
