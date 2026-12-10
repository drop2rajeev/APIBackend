<script setup>
import { onBeforeUnmount, ref, watch } from 'vue';
import { useRoute } from 'vue-router';

defineProps({
    label: { type: String, required: true },
    triggerClass: { type: String, default: 'icon-btn' },
    menuStyle: { type: [String, Object], default: '' },
});

const isOpen = ref(false);
const container = ref(null);
const route = useRoute();

function closeOutside(event) {
    if (!container.value?.contains(event.target)) {
        isOpen.value = false;
    }
}

function closeOnEscape(event) {
    if (event.key === 'Escape') {
        isOpen.value = false;
    }
}

// Listeners live only while the menu is open; any navigation closes it.
watch(isOpen, (open) => {
    const method = open ? 'addEventListener' : 'removeEventListener';
    document[method]('mousedown', closeOutside);
    document[method]('keydown', closeOnEscape);
});
watch(() => route.fullPath, () => (isOpen.value = false));
onBeforeUnmount(() => {
    document.removeEventListener('mousedown', closeOutside);
    document.removeEventListener('keydown', closeOnEscape);
});
</script>

<template>
    <div ref="container" class="dropdown">
        <button
            type="button"
            :class="triggerClass"
            :aria-label="label"
            :aria-expanded="isOpen"
            @click="isOpen = !isOpen"
        >
            <slot name="trigger" />
        </button>
        <div class="dropdown-menu" :hidden="!isOpen" :style="menuStyle" @click="isOpen = false">
            <slot />
        </div>
    </div>
</template>
