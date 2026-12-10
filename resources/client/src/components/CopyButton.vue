<script setup>
import { onBeforeUnmount, ref } from 'vue';
import AppIcon from './AppIcon.vue';

const props = defineProps({
    text: { type: String, required: true },
    label: { type: String, default: '' },
    buttonClass: { type: String, default: 'btn sm' },
});
const isCopied = ref(false);
let timer = null;

async function copy() {
    try {
        await navigator.clipboard.writeText(props.text);
        isCopied.value = true;
        clearTimeout(timer);
        timer = setTimeout(() => (isCopied.value = false), 1500);
    } catch {
        // Clipboard blocked (no permission / insecure page): the text stays visible to copy by hand.
    }
}

onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <button type="button" :class="buttonClass" :title="`Copy ${text}`" @click="copy">
        <slot />{{ label }} <AppIcon :name="isCopied ? 'check' : 'copy'" />
    </button>
</template>
