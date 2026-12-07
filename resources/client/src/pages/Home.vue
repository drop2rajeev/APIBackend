<script setup>
import { computed, onMounted, ref } from 'vue';
import { authApi, signOut } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import ThemeToggle from '../components/ThemeToggle.vue';

const person = ref(null);
const error = ref('');
const isBusy = ref(false);
const isConfirming = ref(false);

const initials = computed(() => (person.value?.name ?? '').split(' ').filter(Boolean).slice(0, 2).map((word) => word[0].toUpperCase()).join(''));

onMounted(() => {
    authApi('/v1/auth/my-profile')
        .then((json) => (person.value = json.data))
        .catch((failure) => (error.value = failure.message));
});

async function end(everywhere) {
    isBusy.value = true;
    // signOut clears the session even when the call fails; App.vue then shows /login.
    await signOut(everywhere).catch(() => {});
}
</script>

<template>
    <header class="top" style="margin-left: 0">
        <div class="brand" style="padding: 0"><div class="brand-mark">B</div>BizDesk</div>
        <div class="top-actions" style="margin-left: auto">
            <ThemeToggle />
        </div>
    </header>

    <main class="main" style="max-width: 640px; margin: 0 auto">
        <div class="page-head">
            <div>
                <h1>Welcome{{ person ? `, ${person.name.split(' ')[0]}` : '' }}</h1>
                <div class="sub">You are signed in to BizDesk.</div>
            </div>
        </div>

        <AppAlert :message="error" />

        <div class="card">
            <div v-if="person" class="row">
                <span class="avatar">{{ initials }}</span>
                <div class="grow">
                    <b>{{ person.name }}</b><br>
                    <small><AppIcon name="mail" /> {{ person.email }}</small>
                </div>
                <span :class="['badge', person.email_verified ? 'ok' : 'warn']">{{ person.email_verified ? 'Email verified' : 'Email not verified' }}</span>
            </div>
            <p v-else-if="!error" class="muted" style="margin: 0">Loading your profile…</p>
            <hr>
            <div class="row">
                <button type="button" class="btn" :disabled="isBusy" @click="end(false)"><AppIcon name="logout" />Sign out</button>
                <button type="button" class="btn danger" :disabled="isBusy" @click="isConfirming = true">Sign out of all devices</button>
            </div>
        </div>

        <div class="alert info mt">
            <AppIcon name="building" />
            <div class="grow"><b>Next: set up your business.</b> Adding your first business comes with the next release; you will find it here.</div>
        </div>
    </main>

    <div v-if="isConfirming" class="modal-back" @click.self="isConfirming = false">
        <div class="modal" role="dialog" aria-modal="true" aria-labelledby="confirm-title" style="width: min(420px, 100%)">
            <h2 id="confirm-title">Sign out of all devices?</h2>
            <p class="muted">Every phone, tablet and browser signed in to your account, this one too, has to sign in again.</p>
            <div class="row mt" style="justify-content: flex-end">
                <button type="button" class="btn" :disabled="isBusy" @click="isConfirming = false">Cancel</button>
                <button type="button" class="btn danger" :disabled="isBusy" @click="end(true)">{{ isBusy ? 'Signing out…' : 'Sign out everywhere' }}</button>
            </div>
        </div>
    </div>
</template>
