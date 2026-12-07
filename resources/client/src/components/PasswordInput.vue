<script setup>
import { ref } from 'vue';
import AppIcon from './AppIcon.vue';

defineOptions({ inheritAttrs: false });

const model = defineModel({ type: String, default: '' });
const isVisible = ref(false);
</script>

<template>
    <div class="eye">
        <input v-bind="$attrs" v-model="model" :type="isVisible ? 'text' : 'password'">
        <button
            type="button"
            :aria-label="isVisible ? 'Hide password' : 'Show password'"
            :title="isVisible ? 'Hide password' : 'Show password'"
            @click="isVisible = !isVisible"
        >
            <AppIcon :name="isVisible ? 'eyeOff' : 'eye'" />
        </button>
    </div>
</template>
