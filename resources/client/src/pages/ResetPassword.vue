<script setup>
import { reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { api } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import AuthLayout from '../components/AuthLayout.vue';
import PasswordInput from '../components/PasswordInput.vue';

const route = useRoute();
const router = useRouter();
const token = String(route.query.token ?? '');
const email = String(route.query.email ?? '');
const form = reactive({ password: '', password_confirmation: '' });
const error = ref('');
const isBusy = ref(false);

async function submit() {
    isBusy.value = true;
    error.value = '';
    try {
        const json = await api('/v1/auth/reset-password', { method: 'POST', body: { email, token, ...form } });
        router.replace({ path: '/login', state: { notice: json.message } });
    } catch (failure) {
        error.value = failure.message;
        isBusy.value = false;
    }
}
</script>

<template>
    <AuthLayout>
        <template #hero>
            <h1>Locked out? <span class="gradient-text">Back in a minute.</span></h1>
            <p class="muted" style="max-width: 470px; font-size: 15px">After a reset every device is signed out, so a lost phone can’t keep billing in your name.</p>
        </template>

        <template v-if="!token || !email">
            <h1>Set a new password</h1>
            <p class="muted mb">This reset link is incomplete.</p>
            <AppAlert message="Open the link from the email again, or ask for a new one." />
            <RouterLink class="btn primary lg block" to="/forgot-password">Send a new link</RouterLink>
        </template>

        <template v-else>
            <h1>Set a new password</h1>
            <p class="muted mb">For <b style="color: var(--text)">{{ email }}</b>. Every device signs out once it is changed.</p>
            <AppAlert :message="error" />
            <form @submit.prevent="submit">
                <input type="email" :value="email" autocomplete="username" readonly hidden>
                <div class="field">
                    <label for="password">New password</label>
                    <PasswordInput id="password" v-model="form.password" autocomplete="new-password" required autofocus />
                    <div class="hint">8 to 72 characters.</div>
                </div>
                <div class="field">
                    <label for="password_confirmation">Confirm new password</label>
                    <PasswordInput id="password_confirmation" v-model="form.password_confirmation" autocomplete="new-password" required />
                </div>
                <button type="submit" class="btn primary lg block" :disabled="isBusy">
                    <AppIcon name="key" />{{ isBusy ? 'Saving…' : 'Reset password' }}
                </button>
            </form>
            <p class="muted mt" style="text-align: center"><RouterLink to="/login">Back to sign in</RouterLink></p>
        </template>
    </AuthLayout>
</template>
