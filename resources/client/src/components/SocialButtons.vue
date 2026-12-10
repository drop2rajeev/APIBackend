<script setup>
import { onMounted, ref } from 'vue';
import { api, socialStateKey } from '../api.js';

const props = defineProps({
    verb: { type: String, default: 'Continue' },
    divider: { type: String, default: 'or' },
    dividerFirst: Boolean,
    disabled: Boolean,
});
const emit = defineEmits(['busy', 'error']);
const NAMES = { google: 'Google', github: 'GitHub' };
const providers = ref([]);

onMounted(() => {
    api('/v1/auth/social/providers')
        .then((json) => {
            const enabled = Array.isArray(json.data) ? json.data : [];
            providers.value = enabled.filter((provider) => NAMES[provider]);
        })
        .catch(() => (providers.value = []));
});

async function start(provider) {
    emit('busy', true);
    emit('error', '');
    try {
        const json = await api(`/v1/auth/social/${provider}/redirect`);
        sessionStorage.setItem(socialStateKey(provider), json.data.state);
        window.location.assign(json.data.url);
    } catch (failure) {
        emit('error', failure.message);
        emit('busy', false);
    }
}
</script>

<template>
    <template v-if="providers.length">
        <div v-if="dividerFirst" class="divider">{{ divider }}</div>
        <div class="stack" style="gap: 8px">
            <button
                v-for="provider in providers"
                :key="provider"
                type="button"
                class="btn lg block"
                :disabled="props.disabled"
                @click="start(provider)"
            >
                <span v-if="provider === 'google'" class="g-logo">G</span>
                <svg v-else width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 .5A11.5 11.5 0 0 0 8.4 22.9c.6.1.8-.3.8-.6v-2c-3.2.7-3.9-1.5-3.9-1.5-.5-1.3-1.3-1.7-1.3-1.7-1-.7.1-.7.1-.7 1.2.1 1.8 1.2 1.8 1.2 1 1.8 2.7 1.3 3.4 1 .1-.8.4-1.3.7-1.6-2.6-.3-5.3-1.3-5.3-5.7 0-1.3.5-2.3 1.2-3.1-.1-.3-.5-1.5.1-3.1 0 0 1-.3 3.2 1.2a11 11 0 0 1 5.8 0c2.2-1.5 3.2-1.2 3.2-1.2.6 1.6.2 2.8.1 3.1.8.8 1.2 1.9 1.2 3.1 0 4.4-2.7 5.4-5.3 5.7.4.4.8 1.1.8 2.2v3.3c0 .3.2.7.8.6A11.5 11.5 0 0 0 12 .5z" /></svg>
                {{ verb }} with {{ NAMES[provider] }}
            </button>
        </div>
        <div v-if="!dividerFirst" class="divider">{{ divider }}</div>
    </template>
</template>
