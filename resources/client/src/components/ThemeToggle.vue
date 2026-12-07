<script setup>
import { ref } from 'vue';
import AppIcon from './AppIcon.vue';

// Light / dark, remembered per browser; main.js applies the first value before mount.
const theme = ref(document.documentElement.dataset.theme);

function toggle() {
    theme.value = theme.value === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.theme = theme.value;
    localStorage.setItem('theme', theme.value);
}
</script>

<template>
    <button type="button" class="icon-btn" title="Light / dark" aria-label="Switch light / dark theme" @click="toggle">
        <AppIcon :name="theme === 'dark' ? 'sun' : 'moon'" />
    </button>
</template>
