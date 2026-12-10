<script setup>
import { watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { AFTER_SIGN_IN_KEY, session } from './api.js';

const route = useRoute();
const router = useRouter();

// A sign-in, a failed refresh or another tab moves the open page to where the session now belongs.
watch(session, (current) => {
    if (!current && route.meta.signedIn) {
        router.replace('/login');
    } else if (current && route.meta.signedOut) {
        const next = sessionStorage.getItem(AFTER_SIGN_IN_KEY);
        sessionStorage.removeItem(AFTER_SIGN_IN_KEY);
        // Only a path of this app, never a full URL someone put in storage.
        router.replace(next?.startsWith('/') && !next.startsWith('//') ? next : '/');
    }
});
</script>

<template>
    <RouterView />
</template>
