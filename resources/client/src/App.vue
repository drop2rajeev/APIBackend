<script setup>
import { watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { session } from './api.js';

const route = useRoute();
const router = useRouter();

// A sign-in, a failed refresh or another tab moves the open page to where the session now belongs.
watch(session, (current) => {
    if (!current && route.meta.signedIn) {
        router.replace('/login');
    } else if (current && route.meta.signedOut) {
        router.replace('/');
    }
});
</script>

<template>
    <RouterView />
</template>
