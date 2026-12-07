<script setup>
import AppIcon from './AppIcon.vue';

defineProps({ type: { type: String, default: 'bad' }, message: { type: String, default: '' } });
</script>

<template>
    <div v-if="message" :class="['alert', type]" :role="type === 'bad' ? 'alert' : 'status'">
        <AppIcon :name="type === 'ok' ? 'check' : 'alert'" />
        <div class="grow">{{ message }}</div>
    </div>
</template>
