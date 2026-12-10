<script setup>
// A yes / no box for an action that is hard to undo.
defineProps({
    title: { type: String, required: true },
    text: { type: String, default: '' },
    action: { type: String, required: true },
    isBusy: { type: Boolean, default: false },
});

defineEmits(['confirm', 'cancel']);
</script>

<template>
    <div class="modal-back" @click.self="$emit('cancel')">
        <div
            class="modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="confirm-title"
            style="width: min(420px, 100%)"
        >
            <h2 id="confirm-title">{{ title }}</h2>
            <p class="muted">{{ text }}</p>
            <div class="row mt" style="justify-content: flex-end">
                <button type="button" class="btn" :disabled="isBusy" @click="$emit('cancel')">Cancel</button>
                <button type="button" class="btn danger" :disabled="isBusy" @click="$emit('confirm')">{{ action }}</button>
            </div>
        </div>
    </div>
</template>
